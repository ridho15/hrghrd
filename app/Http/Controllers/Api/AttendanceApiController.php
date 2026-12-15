<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\AttendanceResource;
use App\Models\Attendance;
use App\Models\AttendanceException;
use App\Models\Branch;
use App\Models\Shift;
use App\Services\AttendanceService;
use App\Services\TimeTrackingNotifier;
use App\Support\Access;
use App\Support\Period;
use Carbon\Carbon;
use Illuminate\Http\Request;

/**
 * @group Presensi
 *
 * Endpoint check-in, check-out, riwayat presensi, QR code, dan pengecualian presensi.
 */
class AttendanceApiController extends Controller
{
    /**
     * Check-In Presensi
     *
     * Lakukan check-in ke shift yang telah disetujui menggunakan kode QR cabang.
     * Memerlukan validasi geofence GPS dan device token.
     *
     * Body: `shift_id`, `qr_code`, `latitude`, `longitude`, `accuracy`, `is_mocked` (opsional), `device_token` (atau `device_hash`)
     */
    public function checkIn(Request $request, AttendanceService $service)
    {
        $user = $request->user();

        $targetBranch = null;
        if ($user->canRoamBranches()) {
            $targetBranch = AttendanceService::resolveBranchForCheckin(
                $user,
                (string) $request->input('qr_code', ''),
                $request->filled('latitude') ? (float) $request->input('latitude') : null,
                $request->filled('longitude') ? (float) $request->input('longitude') : null
            );
        }

        if (! $request->filled('shift_id')) {
            if ($user->isFlexibleSchedule()) {
                $flexibleShift = app(\App\Services\ShiftService::class)->ensureFlexibleShiftOnCheckin($user, null, $targetBranch);
                if ($flexibleShift) {
                    $request->merge(['shift_id' => $flexibleShift->id]);
                }
            } elseif ($user->isOfficeSchedule()) {
                $officeShift = app(\App\Services\ShiftService::class)->ensureOfficeShiftToday($user);
                if ($officeShift) {
                    $request->merge(['shift_id' => $officeShift->id]);
                }
            }
        } elseif ($user->canRoamBranches() && $targetBranch) {
            $existingShift = Shift::where('id', (int) $request->input('shift_id'))->where('user_id', $user->id)->first();
            if ($existingShift && ! Attendance::where('shift_id', $existingShift->id)->exists() && (int) $existingShift->branch_id !== (int) $targetBranch->id) {
                $existingShift->update(['branch_id' => $targetBranch->id]);
            }
        }

        $data = $request->validate([
            'shift_id'     => ['required', 'integer', 'exists:shifts,id'],
            'qr_code'      => ['required', 'string'],
            'latitude'     => ['nullable', 'numeric', 'between:-90,90'],
            'longitude'    => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy'     => ['nullable', 'numeric', 'min:0'],
            'is_mocked'    => ['nullable', 'boolean'],
            'device_token' => ['nullable', 'string'],
            'device_hash'  => ['nullable', 'string'],
        ]);

        // Siapkan device token
        $deviceToken = (string) (
            $data['device_token']
            ?? $data['device_hash']
            ?? $request->header('X-Device-Token')
            ?? $request->header('X-Device-Id')
            ?? ($user->device_hash ? '' : 'mobile_app_' . $user->id)
        );

        $qrRaw = strtoupper(trim($data['qr_code']));
        $qrToken = str_contains($qrRaw, ':') ? (explode(':', $qrRaw)[1] ?? $qrRaw) : $qrRaw;

        $actInput = [
            'qr_code'   => $qrToken,
            'kiosk_device' => TimeTrackingNotifier::deviceFromQr($qrRaw),
            // Selfie: berkas multipart `selfie` atau base64/data URL di field `selfie`.
            'selfie' => $request->file('selfie') ?? $request->input('selfie'),
            'selfie_captured_at' => $request->input('selfie_captured_at'),
            'latitude'  => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'accuracy'  => $data['accuracy'] ?? null,
            'is_mocked' => $data['is_mocked'] ?? false,
        ];

        try {
            // requireChallenge: false — klien mobile Bearer-token tidak membawa
            // cookie sesi antar-request, sehingga tantangan berbasis sesi (dipakai
            // alur web/kiosk) tidak bisa diverifikasi secara sah di sini. Proteksi
            // anti-duplikasi untuk jalur ini sudah dijamin oleh pengecekan presensi
            // yang sudah ada + rotasi QR 3 menit + pengikatan device_hash di atas.
            $service->act($user, $data['shift_id'], 'in', $actInput, $deviceToken, requireChallenge: false);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first(),
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Aksi presensi ditolak.',
            ], $e->getStatusCode());
        }

        $attendance = Attendance::with(['shift.branch'])
            ->where('shift_id', $data['shift_id'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->first();

        return response()->json([
            'success' => true,
            'message' => 'Check-in berhasil tercatat.',
            'data'    => $attendance ? new AttendanceResource($attendance) : null,
        ], 201);
    }

    /**
     * Check-Out Presensi
     *
     * Lakukan check-out dari shift aktif. Menghitung keterlambatan dan durasi lembur otomatis.
     *
     * Body: `shift_id`, `latitude`, `longitude`, `accuracy`, `is_mocked` (opsional), `device_token`
     */
    public function checkOut(Request $request, AttendanceService $service)
    {
        $user = $request->user();

        if (! $request->filled('shift_id') && ($user->isOfficeSchedule() || $user->isFlexibleSchedule())) {
            $activeAtt = Attendance::where('user_id', $user->id)
                ->whereNotNull('checkin_at')
                ->whereNull('checkout_at')
                ->latest('id')
                ->first();
            if ($activeAtt) {
                $request->merge(['shift_id' => $activeAtt->shift_id]);
            }
        }

        $data = $request->validate([
            'shift_id'     => ['required', 'integer', 'exists:shifts,id'],
            'qr_code'      => ['required', 'string'],
            'latitude'     => ['nullable', 'numeric', 'between:-90,90'],
            'longitude'    => ['nullable', 'numeric', 'between:-180,180'],
            'accuracy'     => ['nullable', 'numeric', 'min:0'],
            'is_mocked'    => ['nullable', 'boolean'],
            'device_token' => ['nullable', 'string'],
            'device_hash'  => ['nullable', 'string'],
        ]);

        $deviceToken = (string) (
            $data['device_token']
            ?? $data['device_hash']
            ?? $request->header('X-Device-Token')
            ?? $request->header('X-Device-Id')
            ?? ($user->device_hash ? '' : 'mobile_app_' . $user->id)
        );

        $qrRaw = strtoupper(trim($data['qr_code']));
        $qrToken = str_contains($qrRaw, ':') ? (explode(':', $qrRaw)[1] ?? $qrRaw) : $qrRaw;

        $actInput = [
            'qr_code'   => $qrToken,
            'kiosk_device' => TimeTrackingNotifier::deviceFromQr($qrRaw),
            // Selfie: berkas multipart `selfie` atau base64/data URL di field `selfie`.
            'selfie' => $request->file('selfie') ?? $request->input('selfie'),
            'selfie_captured_at' => $request->input('selfie_captured_at'),
            'latitude'  => $data['latitude'] ?? null,
            'longitude' => $data['longitude'] ?? null,
            'accuracy'  => $data['accuracy'] ?? null,
            'is_mocked' => $data['is_mocked'] ?? false,
        ];

        try {
            // requireChallenge: false — lihat penjelasan di checkIn().
            $service->act($user, $data['shift_id'], 'out', $actInput, $deviceToken, requireChallenge: false);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json([
                'success' => false,
                'message' => collect($e->errors())->flatten()->first(),
                'errors'  => $e->errors(),
            ], 422);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json([
                'success' => false,
                'message' => $e->getMessage() ?: 'Aksi presensi ditolak.',
            ], $e->getStatusCode());
        }

        $attendance = Attendance::with(['shift.branch'])
            ->where('shift_id', $data['shift_id'])
            ->where('user_id', $user->id)
            ->latest('id')
            ->first();

        return response()->json([
            'success' => true,
            'message' => 'Check-out berhasil tercatat.',
            'data'    => $attendance ? new AttendanceResource($attendance) : null,
        ]);
    }

    /**
     * Riwayat Presensi
     *
     * Daftar presensi terpaginasi (milik pribadi untuk karyawan, atau cabang untuk manager).
     *
     * Query: `month` (YYYY-MM), `user_id`, `page`, `per_page`
     */
    public function history(Request $request)
    {
        $request->validate([
            'month' => ['nullable', 'regex:/^\d{4}-(0[1-9]|1[0-2])$/'],
        ]);

        $user = $request->user();
        $mineOnly = $request->boolean('mine');
        $perPage = min((int) ($request->query('per_page', 15)), 50);

        $query = Attendance::with(['shift.branch', 'shift.exceptions', 'user', 'exception'])
            ->when($mineOnly || ! Access::manager(), fn ($q) => $q->where('user_id', $user->id))
            ->when(! $mineOnly && Access::manager() && ! Access::admin(), fn ($q) => $q->whereHas(
                'user', fn ($u) => $u->where('branch_id', $user->branch_id)
            ))
            ->when($request->query('month'), function ($q, $month) {
                $base = Carbon::createFromFormat('Y-m-d', $month . '-01');
                $start = $base->copy()->startOfMonth()->toDateTimeString();
                $end = $base->copy()->endOfMonth()->toDateTimeString();
                $q->whereHas('shift', fn ($s) => $s->whereBetween('start_at', [$start, $end]));
            })
            ->when(! $mineOnly && $request->query('user_id') && Access::manager(), fn ($q) => $q->where('user_id', $request->query('user_id')))
            ->latest('id');

        $paginator = $query->paginate($perPage);

        return response()->json([
            'success' => true,
            'data'    => AttendanceResource::collection($paginator->items()),
            'meta'    => [
                'current_page' => $paginator->currentPage(),
                'per_page'     => $paginator->perPage(),
                'total'        => $paginator->total(),
                'last_page'    => $paginator->lastPage(),
            ],
        ]);
    }

    /**
     * Generate QR Code Cabang
     *
     * Menghasilkan kode QR cabang yang berlaku selama 3 menit (180 detik).
     * Hanya dapat diakses oleh Manager dan Admin.
     *
     * Query: `branch_id` (opsional untuk manager, default cabangnya)
     */
    public function qrCode(Request $request)
    {
        if (! Access::manager()) {
            return response()->json(['success' => false, 'message' => 'Akses ditolak. Diperlukan role Manager.'], 403);
        }

        $branchId = (int) ($request->query('branch_id') ?: $request->user()->branch_id);

        if (! Access::branch($branchId)) {
            return response()->json(['success' => false, 'message' => 'Anda tidak memiliki akses ke cabang ini.'], 403);
        }

        $branch = Branch::findOrFail($branchId);
        $interval = AttendanceService::QR_INTERVAL_SECONDS;
        $slot = intdiv(now()->timestamp, $interval);

        $code = AttendanceService::qr($branch, $slot);

        return response()->json([
            'success' => true,
            'data'    => [
                'code'       => $code,
                'qr_payload' => $code,
                'expires_at' => ($slot + 1) * $interval,
                'expires_in' => max(0, ($slot + 1) * $interval - now()->timestamp),
                'branch'     => [
                    'id'   => $branch->id,
                    'name' => $branch->name,
                    'code' => $branch->code,
                ],
            ],
        ]);
    }

    /**
     * Ajukan Pengecualian Presensi
     *
     * Mengajukan form kendala/pengecualian jika presensi check-in/check-out terkendala teknis.
     *
     * Body: `action` (in|out), `reason` (min:10 karakter)
     */
    public function exception(Request $request, int $shiftId)
    {
        $data = $request->validate([
            'action' => ['required', 'in:in,out'],
            'reason' => ['required', 'string', 'min:10', 'max:500'],
        ]);

        $shift = Shift::where('id', $shiftId)
            ->where('user_id', $request->user()->id)
            ->first();

        if (! $shift || $shift->status !== 'approved') {
            return response()->json([
                'success' => false,
                'message' => 'Shift tidak ditemukan atau belum disetujui.',
            ], 403);
        }

        Period::writable($shift->branch_id, $shift->start_at->toDateString());

        $duplicate = AttendanceException::where('shift_id', $shiftId)
            ->where('action', $data['action'])
            ->pending()
            ->exists();

        if ($duplicate) {
            return response()->json([
                'success' => false,
                'message' => 'Pengecualian untuk tindakan ini sudah menunggu keputusan.',
            ], 409);
        }

        $exception = AttendanceException::create([
            'user_id'      => $request->user()->id,
            'shift_id'     => $shiftId,
            'action'       => $data['action'],
            'claimed_time' => $data['claimed_time'] ?? null,
            'reason'       => $data['reason'],
            'status'       => 'pending',
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Pengecualian berhasil diajukan. Menunggu keputusan Manager.',
            'data'    => [
                'exception_id' => $exception->id,
                'action'       => $exception->action,
                'claimed_time' => $exception->claimed_time,
                'status'       => $exception->status,
            ],
        ], 201);
    }
}
