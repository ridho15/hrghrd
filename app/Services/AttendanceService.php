<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\AttendanceAttempt;
use App\Models\AttendanceException;
use App\Models\Branch;
use App\Models\Shift;
use App\Models\User;
use App\Support\Access;
use App\Support\Audit;
use App\Support\OfficeNetwork;
use App\Support\Period;
use App\Support\Rules;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class AttendanceService
{
    /**
     * Interval rotasi kode QR presensi dalam satuan detik (3 menit = 180 detik).
     */
    public const QR_INTERVAL_SECONDS = 180;

    public static function qr(object $branch, ?int $slot = null): string
    {
        $slot ??= intdiv(now()->timestamp, self::QR_INTERVAL_SECONDS);
        $hash = hash_hmac('sha256', $branch->id . '|' . $slot, $branch->qr_secret);
        $digits = preg_replace('/\D/', '', $hash);

        return substr(str_pad($digits, 8, '0'), 0, 8);
    }

    /**
     * Mengenali cabang target untuk check-in, khususnya bagi karyawan dengan hak akses multi-cabang (roaming).
     */
    public static function resolveBranchForCheckin(object $user, string $qrCode, ?float $latitude = null, ?float $longitude = null): ?Branch
    {
        $canRoam = method_exists($user, 'canRoamBranches') && $user->canRoamBranches();

        if (! $canRoam) {
            return $user->branch_id ? Branch::find($user->branch_id) : null;
        }

        $rawQr = strtoupper(trim($qrCode));
        $prefixBranchCode = null;
        $token = $rawQr;

        if (str_contains($rawQr, ':')) {
            $parts = explode(':', $rawQr, 2);
            $prefixBranchCode = trim($parts[0]);
            $token = trim($parts[1] ?? '');
        }

        $activeBranches = Branch::where('active', true)->get();
        $slot = intdiv(now()->timestamp, self::QR_INTERVAL_SECONDS);

        // 1. Jika QR memiliki prefix kode cabang (contoh: BDG01:84920173), prioritaskan cabang tersebut
        if ($prefixBranchCode !== null && $prefixBranchCode !== '') {
            $branchByPrefix = $activeBranches->first(function ($b) use ($prefixBranchCode) {
                return strtoupper((string) $b->code) === $prefixBranchCode
                    || (string) $b->id === $prefixBranchCode;
            });

            if ($branchByPrefix) {
                $qrValid = hash_equals(self::qr($branchByPrefix, $slot), $token)
                    || hash_equals(self::qr($branchByPrefix, $slot - 1), $token);

                if ($qrValid) {
                    return $branchByPrefix;
                }
            }
        }

        // 2. Cocokkan token QR dengan seluruh cabang aktif
        if ($token !== '') {
            $matchingBranches = [];
            foreach ($activeBranches as $branch) {
                $qrValid = hash_equals(self::qr($branch, $slot), $token)
                    || hash_equals(self::qr($branch, $slot - 1), $token);

                if ($qrValid) {
                    $matchingBranches[] = $branch;
                }
            }

            if (count($matchingBranches) === 1) {
                return $matchingBranches[0];
            }

            if (count($matchingBranches) > 1 && $latitude !== null && $longitude !== null) {
                foreach ($matchingBranches as $branch) {
                    if ($branch->latitude !== null && $branch->longitude !== null) {
                        $dist = self::distance((float) $branch->latitude, (float) $branch->longitude, $latitude, $longitude);
                        if ($dist <= (float) $branch->radius_m) {
                            return $branch;
                        }
                    }
                }

                return $matchingBranches[0];
            }
        }

        // 3. Jika QR tidak cocok (atau format khusus), tetapi koordinat GPS berada dalam radius cabang aktif
        if ($latitude !== null && $longitude !== null) {
            foreach ($activeBranches as $branch) {
                if ($branch->latitude !== null && $branch->longitude !== null) {
                    $dist = self::distance((float) $branch->latitude, (float) $branch->longitude, $latitude, $longitude);
                    if ($dist <= (float) $branch->radius_m) {
                        return $branch;
                    }
                }
            }
        }

        // 4. Fallback ke cabang penempatan induk (Home Branch) jika tidak ada cabang roaming yang cocok
        return $user->branch_id ? Branch::find($user->branch_id) : null;
    }

    // $requireChallenge hanya valid untuk pemanggil berbasis sesi browser (AttendanceController
    // web), di mana `attendance_challenge` ditaruh di sesi saat halaman dimuat (DashboardController)
    // dan dicocokkan kembali saat form disubmit lewat sesi cookie yang sama. Klien mobile berbasis
    // Bearer token (Sanctum) tidak membawa cookie sesi antar-request, sehingga tidak pernah ada
    // kontinuitas sesi untuk dicocokkan; AttendanceApiController memanggil dengan false.
    public function act(object $user, int $shiftId, string $action, array $input, string $deviceToken, bool $requireChallenge = true): void
    {
        abort_unless(in_array($action, ['in', 'out'], true), 404);
        $branchCode = null;

        try {
            DB::transaction(function () use ($user, $shiftId, $action, $input, $deviceToken, $requireChallenge, &$branchCode) {
                $shift = Shift::where('id', $shiftId)->where('user_id', $user->id)->first();
                $now = now('Asia/Jakarta');

                if (! $shift || $shift->status !== 'approved') {
                    $this->reject($user->id, $shiftId, $action, 'Shift tidak disetujui', [], $now);
                }

                $attendance = Attendance::where('shift_id', $shiftId)->first();
                if ($action === 'in' && $attendance) {
                    $this->reject($user->id, $shiftId, $action, 'Check-in sudah tercatat', [], $now);
                }

                $targetBranch = null;
                if (method_exists($user, 'canRoamBranches') && $user->canRoamBranches()) {
                    $targetBranch = self::resolveBranchForCheckin(
                        $user,
                        (string) ($input['qr_code'] ?? ''),
                        isset($input['latitude']) ? (float) $input['latitude'] : null,
                        isset($input['longitude']) ? (float) $input['longitude'] : null
                    );
                }

                $branch = $targetBranch ?: Branch::find($shift->branch_id);
                if (! $branch) {
                    $this->reject($user->id, $shiftId, $action, 'Cabang tidak ditemukan', [], $now);
                }
                $branchCode = $branch->code;

                Period::writable($branch->id, $shift->start_at->toDateString());

                // Shift terakhir: absen pulang menunggu laporan tutup tempat usaha (foto gembok + video).
                if ($action === 'out' && app(\App\Services\StoreCheck\StoreCheckService::class)->blocksCheckout($shift)) {
                    throw ValidationException::withMessages(['attendance' => 'Kirim laporan tutup tempat usaha (foto gembok, foto proses, dan video mengunci) dulu di menu Buka/Tutup Tempat Usaha, lalu absen pulang.']);
                }

                $isCrossBranchAllowed = (bool) ($shift->allow_cross_branch ?? false);
                if (! (method_exists($user, 'canRoamBranches') && $user->canRoamBranches()) && ! $isCrossBranchAllowed && $user->branch_id && (int) $shift->branch_id !== (int) $user->branch_id) {
                    $this->reject($user->id, $shiftId, $action, 'Cabang shift tidak sesuai dengan cabang penempatan karyawan', [], $now);
                }

                if ($action === 'in' && $targetBranch && (int) $shift->branch_id !== (int) $targetBranch->id && ! Attendance::where('shift_id', $shift->id)->exists()) {
                    $shift->update(['branch_id' => $targetBranch->id]);
                }

                $evidence = [
                    'server_at' => $now->toIso8601String(),
                    'branch_id' => $branch->id,
                    'latitude' => isset($input['latitude']) ? round((float) $input['latitude'], 5) : null,
                    'longitude' => isset($input['longitude']) ? round((float) $input['longitude'], 5) : null,
                    'accuracy_m' => isset($input['accuracy']) ? round((float) $input['accuracy']) : null,
                    'device_hash' => hash('sha256', $deviceToken),
                    'ip' => request()->ip(),
                ];

                if (! $deviceToken) {
                    $this->reject($user->id, $shiftId, $action, 'Identitas browser belum terbaca. Buka ulang lewat Safari/Chrome biasa (bukan link WhatsApp atau mode privat), lalu coba lagi', $evidence, $now);
                }

                if ($user->device_hash && ! hash_equals($user->device_hash, $evidence['device_hash'])) {
                    $this->reject($user->id, $shiftId, $action, 'Perangkat berbeda (browser atau aplikasi tidak cocok dengan HP yang terdaftar). Gunakan browser yang biasa dipakai', $evidence, $now);
                }

                if ($requireChallenge && session()->has('attendance_challenge')) {
                    if (array_key_exists('challenge', $input) && $input['challenge'] !== '' && ! hash_equals((string) session('attendance_challenge'), (string) $input['challenge'])) {
                        $this->reject($user->id, $shiftId, $action, 'Tantangan tidak cocok', $evidence, $now);
                    }
                    session()->forget('attendance_challenge');
                }

                $slot = intdiv(now()->timestamp, self::QR_INTERVAL_SECONDS);
                $rawInputQr = strtoupper(trim((string) ($input['qr_code'] ?? '')));
                $inputQrToken = str_contains($rawInputQr, ':') ? (explode(':', $rawInputQr, 2)[1] ?? $rawInputQr) : $rawInputQr;

                $qrValid = hash_equals(self::qr($branch, $slot), $inputQrToken)
                    || hash_equals(self::qr($branch, $slot - 1), $inputQrToken);

                if (! $qrValid) {
                    $this->reject($user->id, $shiftId, $action, 'Kode cabang kedaluwarsa atau salah', $evidence, $now);
                }

                if ($branch->latitude === null || $branch->longitude === null || ! isset($input['latitude'], $input['longitude'], $input['accuracy'])) {
                    $this->reject($user->id, $shiftId, $action, 'Lokasi cabang atau GPS tidak tersedia', $evidence, $now);
                }

                // Android melaporkan lokasi yang berasal dari aplikasi fake-GPS/mock
                // location provider lewat flag ini (dikirim klien dari Position.isMocked
                // milik package geolocator). Koordinat yang cocok dengan geofence tidak
                // berarti apa-apa kalau sumbernya memang palsu, jadi ditolak langsung
                // di sini sebelum pengecekan jarak.
                $evidence['is_mocked'] = (bool) ($input['is_mocked'] ?? false);
                if ($evidence['is_mocked']) {
                    $this->reject($user->id, $shiftId, $action, 'Lokasi GPS terdeteksi palsu (mock location). Matikan aplikasi fake-GPS sebelum presensi', $evidence, $now);
                }

                $distance = self::distance((float) $branch->latitude, (float) $branch->longitude, (float) $input['latitude'], (float) $input['longitude']);
                $evidence['distance_m'] = round($distance);

                if ((float) $input['accuracy'] > 100) {
                    $this->reject(
                        $user->id,
                        $shiftId,
                        $action,
                        'Akurasi sinyal GPS perangkat rendah (±' . round((float) $input['accuracy']) . 'm). Harap aktifkan Wi-Fi atau dekati jendela untuk mengunci sinyal GPS.',
                        $evidence,
                        $now
                    );
                }

                if ($distance > $branch->radius_m) {
                    $this->reject(
                        $user->id,
                        $shiftId,
                        $action,
                        'Posisi terdeteksi berjarak ' . round($distance) . ' meter dari kantor (Batas radius cabang: ' . $branch->radius_m . ' meter).',
                        $evidence,
                        $now
                    );
                }

                // WiFi kantor: check-in hanya dari IP publik kantor cabang (bila diwajibkan).
                if ($action === 'in' && ! OfficeNetwork::allows($branch, request()->ip())) {
                    $this->reject($user->id, $shiftId, $action, 'Tidak tersambung ke WiFi kantor. Sambungkan HP ke WiFi kantor cabang lalu coba lagi', $evidence, $now);
                }

                // Selfie langsung dari kamera (wajib per cabang): ditolak bila tidak valid/dipakai ulang.
                $selfie = null;
                $selfieBytes = SelfieGuard::bytesFrom($input['selfie'] ?? null);
                if ($action === 'in' && ($branch->checkin_selfie_required ?? false) && $selfieBytes === null) {
                    $this->reject($user->id, $shiftId, $action, 'Selfie wajib diambil langsung dari kamera saat check-in', $evidence, $now);
                }
                if ($action === 'in' && $selfieBytes !== null) {
                    $selfie = app(SelfieGuard::class)->analyze($selfieBytes, (int) $user->id, isset($input['selfie_captured_at']) ? (string) $input['selfie_captured_at'] : null);
                    if ($selfie['reject']) {
                        $this->reject($user->id, $shiftId, $action, $selfie['reject'], $evidence, $now);
                    }
                }

                $start = Carbon::parse($shift->start_at, 'Asia/Jakarta');
                $end = Carbon::parse($shift->end_at, 'Asia/Jakarta');
                $attendance = Attendance::where('shift_id', $shiftId)->first();

                $isFlexible = $user->isFlexibleSchedule();

                if ($action === 'in') {
                    if ($attendance) {
                        $this->reject($user->id, $shiftId, $action, 'Check-in sudah tercatat', $evidence, $now);
                    }
                    if (! $isFlexible) {
                        if ($now->lt($start->copy()->subMinutes(Rules::int('checkin_early_minutes')))) {
                            $this->reject($user->id, $shiftId, $action, 'Terlalu awal', $evidence, $now);
                        }
                        if ($now->gt($end)) {
                            $this->reject($user->id, $shiftId, $action, 'Shift telah selesai', $evidence, $now);
                        }

                        $late = max(0, (int) $start->diffInMinutes($now, false));
                        if ($late > Rules::int('late_reject_minutes')) {
                            $this->reject($user->id, $shiftId, $action, 'Batas waktu keterlambatan check-in telah terlewat (' . $late . ' menit). Silakan ajukan form pengecualian presensi', $evidence, $now);
                        }
                    }
                } else {
                    if (! $attendance || ! $attendance->checkin_at || $attendance->checkout_at) {
                        $this->reject($user->id, $shiftId, $action, 'Check-out tidak sah atau ganda', $evidence, $now);
                    }
                    if (! $isFlexible) {
                        if ($now->lt(Carbon::parse($attendance->checkin_at, 'Asia/Jakarta')) ||
                            $now->gt($end->copy()->addHours(Rules::int('checkout_late_hours')))) {
                            $this->reject($user->id, $shiftId, $action, 'Di luar jendela check-out', $evidence, $now);
                        }
                    } else {
                        if ($now->lt(Carbon::parse($attendance->checkin_at, 'Asia/Jakarta'))) {
                            $this->reject($user->id, $shiftId, $action, 'Waktu check-out mendahului waktu check-in', $evidence, $now);
                        }
                    }
                }

                if (! $user->device_hash) {
                    User::where('id', $user->id)->update(['device_hash' => $evidence['device_hash']]);
                }

                if ($action === 'in') {
                    $late = $isFlexible ? 0 : max(0, (int) $start->diffInMinutes($now, false));
                    $units = $isFlexible ? 0 : Rules::lateUnits($late);
                    $prior = AttendanceAttempt::where('user_id', $user->id)->where('result', 'accepted')
                        ->where('server_at', '>=', $now->copy()->subHour())->where('shift_id', '!=', $shiftId)->exists();

                    $attendance = Attendance::create([
                        'shift_id' => $shiftId,
                        'user_id' => $user->id,
                        'checkin_at' => $now,
                        'status' => $units ? 'late' : 'present',
                        'late_minutes' => $late,
                        'late_units' => $units,
                        'checkin_evidence' => $evidence,
                        'flags' => $prior ? ['Beberapa absensi dalam satu jam'] : [],
                    ]);

                    if ($selfie !== null) {
                        $this->recordSelfie($attendance, $user, $branch, $selfieBytes, $selfie);
                    }
                } else {
                    // Untuk karyawan jam bebas (flexible), perbarui end_at pada shift dinamis sesuai jam checkout aktual
                    if ($isFlexible) {
                        $shift->update(['end_at' => $now]);
                    }

                    $durationMinutes = (int) Carbon::parse($attendance->checkin_at, 'Asia/Jakarta')->diffInMinutes($now);
                    $flags = $attendance->flags ?? [];
                    $status = $attendance->status;

                    if (! $isFlexible && $durationMinutes < Rules::int('min_work_duration_minutes')) {
                        $flags[] = 'Durasi kerja sangat singkat (< ' . Rules::int('min_work_duration_minutes') . ' menit): ' . $durationMinutes . ' menit';
                        $status = 'early_checkout';
                    }

                    $overtime = $this->resolveOvertimeMinutes($shift, $end, $now, $isFlexible, $flags);

                    $attendance->update([
                        'checkout_at' => $now,
                        'checkout_evidence' => $evidence,
                        'status' => $status,
                        'overtime_minutes' => $overtime,
                        'flags' => $flags,
                    ]);
                }

                $this->attempt($user->id, $shiftId, $action, 'accepted', null, $evidence, $now);
                Audit::record('attendance', $attendance->id, $action === 'in' ? 'checkin' : 'checkout');
            });

            // Setelah presensi tersimpan: beri tahu Time Tracking (komputer bersama / default cabang).
            app(TimeTrackingNotifier::class)->attendance($user, $action, $input['kiosk_device'] ?? null, null, $branchCode);
        } catch (ValidationException $e) {
            // Setelah rollback: beri tahu admin bila ditolak karena perangkat berbeda.
            if (str_starts_with((string) ($e->errors()['attendance'][0] ?? ''), 'Perangkat berbeda') && $user instanceof User && $user->device_hash) {
                \App\Support\AdminNotifier::deviceLocked($user, $action === 'in' ? 'absen masuk' : 'absen pulang');
            }
            $shift = Shift::find($shiftId);
            $branch = $shift ? Branch::find($shift->branch_id) : null;
            $distance = $branch && isset($input['latitude'], $input['longitude'])
                ? round(self::distance((float) $branch->latitude, (float) $branch->longitude, (float) $input['latitude'], (float) $input['longitude'])) : null;

            $rawInputQr = strtoupper(trim((string) ($input['qr_code'] ?? '')));
            $inputQrToken = str_contains($rawInputQr, ':') ? (explode(':', $rawInputQr, 2)[1] ?? $rawInputQr) : $rawInputQr;
            $slot = intdiv(now()->timestamp, self::QR_INTERVAL_SECONDS);

            $this->attempt($user->id, $shiftId, $action, 'rejected', $e->errors()['attendance'][0] ?? 'Ditolak', [
                'latitude' => $input['latitude'] ?? null,
                'longitude' => $input['longitude'] ?? null,
                'accuracy_m' => $input['accuracy'] ?? null,
                'distance_m' => $distance,
                'qr_valid' => $branch ? (
                    hash_equals(self::qr($branch, $slot), $inputQrToken) ||
                    hash_equals(self::qr($branch, $slot - 1), $inputQrToken)
                ) : false,
                'device_token_empty' => $deviceToken === '',
                'submitted_device_hash' => $deviceToken !== '' ? substr(hash('sha256', $deviceToken), 0, 8) : null,
                'device_matches' => $deviceToken !== '' && (! $user->device_hash || hash_equals($user->device_hash, hash('sha256', $deviceToken))),
                'ip' => request()->ip(),
            ], now('Asia/Jakarta'));

            if ($user->isFlexibleSchedule() && $action === 'in' && $shift && ! $shift->attendance()->exists()) {
                $shift->delete();
            }

            throw $e;
        }
    }

    /**
     * Lembur dari absen pulang melewati akhir shift, memakai ambang dan batas
     * harian aturan lembur cabang/jabatan (batas 0 = tanpa batas).
     *
     * @return array{0: int, 1: int, 2: int} [menit lembur, menit sebelum batas, batas harian]
     */
    /**
     * Simpan selfie check-in; yang mencurigakan ditandai dan admin cabang diberi tahu.
     *
     * @param  array{flags: array<int, string>, sha256: string, phash: ?string, ext: string}  $analysis
     */
    private function recordSelfie(Attendance $attendance, object $user, Branch $branch, string $bytes, array $analysis): void
    {
        $guard = app(SelfieGuard::class);
        $suspect = array_values(array_diff($analysis['flags'], ['low_resolution', 'analysis_unavailable', 'too_bright']));
        $selfie = \App\Models\AttendanceSelfie::create([
            'user_id' => $user->id,
            'attendance_id' => $attendance->id,
            'branch_id' => $branch->id,
            'path' => $guard->store($bytes, $analysis['ext']),
            'sha256' => $analysis['sha256'],
            'phash' => $analysis['phash'],
            'flags' => $analysis['flags'],
            'status' => $suspect ? 'suspect' : 'ok',
        ]);

        if ($suspect) {
            $reasons = implode('; ', array_map(fn ($f) => \App\Models\AttendanceSelfie::FLAG_LABELS[$f] ?? $f, $suspect));
            \App\Support\AdminNotifier::push(
                'selfie_suspect',
                'selfie_suspect:' . $selfie->id,
                $branch->id,
                (int) $user->id,
                'Selfie mencurigakan: ' . ($user->name ?? 'Karyawan'),
                'Check-in ' . now('Asia/Jakarta')->format('d M H.i') . ' di ' . $branch->name . '. ' . $reasons . '.',
                route('attendance.selfies', ['status' => 'suspect']),
            );
        }
    }

    public static function overtimeFromExtra(object $shift, int $extra, bool $isFlexible = false): array
    {
        $positionId = $shift->position_id ?? (isset($shift->user_id) ? \App\Models\User::whereKey($shift->user_id)->value('position_id') : null);
        $policy = \App\Support\OvertimePolicy::for($shift->branch_id ? (int) $shift->branch_id : null, $positionId ? (int) $positionId : null);
        if ($isFlexible) {
            return [0, 0, $policy['max_daily_minutes']];
        }

        $threshold = max(0, (int) $policy['threshold_minutes']);
        $raw = ($extra > 0 && $extra >= $threshold) ? $extra : 0;

        return [\App\Support\OvertimePolicy::cap($raw, $policy['max_daily_minutes']), $raw, $policy['max_daily_minutes']];
    }

    public function reviewException(AttendanceException $ex, User $reviewer, string $decision, string $reviewNote, ?string $actualTime = null): void
    {
        abort_unless($ex->status === 'pending', 409);
        $shift = $ex->shift;
        abort_unless(Access::branch($shift->branch_id), 403);
        abort_if($ex->user_id === $reviewer->id && ! Access::admin(), 403, 'Manajer tidak dapat menyetujui pengajuan pengecualian sendiri.');
        Period::writableShift($shift);

        $checkinAt = null;
        $checkoutAt = null;
        DB::transaction(function () use ($ex, $shift, $reviewer, $decision, $reviewNote, $actualTime, &$checkinAt, &$checkoutAt) {
            if ($decision === 'approved') {
                $attendance = Attendance::where('shift_id', $shift->id)->first();
                $shiftDate = Carbon::parse($shift->start_at, 'Asia/Jakarta')->toDateString();

                $timeToUse = $actualTime ?: $ex->claimed_time;
                if ($timeToUse) {
                    $claimed = Carbon::parse($shiftDate . ' ' . $timeToUse, 'Asia/Jakarta');
                } else {
                    $claimed = $ex->action === 'in'
                        ? Carbon::parse($shift->start_at, 'Asia/Jakarta')
                        : Carbon::parse($shift->end_at, 'Asia/Jakarta');
                }

                if ($ex->action === 'in') {
                    abort_if($attendance && $attendance->checkin_at, 409, 'Sudah check-in.');
                    $late = max(0, (int) Carbon::parse($shift->start_at, 'Asia/Jakarta')->diffInMinutes($claimed, false));
                    $values = [
                        'checkin_at' => $claimed,
                        'status' => 'corrected',
                        'late_minutes' => $late,
                        'late_units' => Rules::lateUnits($late),
                        'checkin_evidence' => ['exception_id' => $ex->id, 'approved_by' => $reviewer->id],
                    ];

                    if ($attendance) {
                        $attendance->update($values);
                    } else {
                        Attendance::create($values + ['shift_id' => $shift->id, 'user_id' => $ex->user_id]);
                    }

                    if (! $attendance?->checkout_at) {
                        $checkinAt = $claimed;
                    }
                } else {
                    abort_unless($attendance && $attendance->checkin_at && ! $attendance->checkout_at, 409, 'Check-in belum ada atau sudah check-out.');
                    abort_if($claimed->lt(Carbon::parse($attendance->checkin_at, 'Asia/Jakarta')), 409);
                    $durationMinutes = (int) Carbon::parse($attendance->checkin_at, 'Asia/Jakarta')->diffInMinutes($claimed);
                    $flags = $attendance->flags ?? [];
                    $status = 'corrected';
                    if ($durationMinutes < Rules::int('min_work_duration_minutes')) {
                        $flags[] = 'Durasi kerja sangat singkat (< ' . Rules::int('min_work_duration_minutes') . ' menit): ' . $durationMinutes . ' menit';
                        $status = 'early_checkout';
                    }

                    $isFlexible = (bool) (User::find($ex->user_id)?->isFlexibleSchedule() ?? false);
                    $overtime = $this->resolveOvertimeMinutes(
                        $shift,
                        Carbon::parse($shift->end_at, 'Asia/Jakarta'),
                        $claimed,
                        $isFlexible,
                        $flags
                    );

                    $attendance->update([
                        'checkout_at' => $claimed,
                        'checkout_evidence' => ['exception_id' => $ex->id, 'approved_by' => $reviewer->id],
                        'status' => $status,
                        'overtime_minutes' => $overtime,
                        'flags' => $flags,
                    ]);
                    $checkoutAt = $claimed;
                }
            } elseif ($decision === 'rejected') {
                $attendance = Attendance::where('shift_id', $shift->id)
                    ->where('user_id', $ex->user_id)
                    ->first();

                $auditFlag = [
                    'exception_rejected' => true,
                    'note' => $reviewNote,
                    'label' => 'Pengajuan pengecualian ditolak oleh ' . $reviewer->name . ($reviewNote ? ': ' . $reviewNote : ''),
                ];

                if ($attendance) {
                    $flags = $attendance->flags ?? [];
                    $flags[] = $auditFlag;
                    $status = $attendance->checkin_at ? 'rejected' : 'absent';
                    $attendance->update([
                        'status' => $status,
                        'flags' => $flags,
                    ]);
                } else {
                    Attendance::create([
                        'shift_id' => $shift->id,
                        'user_id' => $ex->user_id,
                        'status' => 'absent',
                        'late_minutes' => 0,
                        'late_units' => 0,
                        'overtime_minutes' => 0,
                        'flags' => [$auditFlag],
                    ]);
                }
            }

            $ex->update([
                'status' => $decision,
                'review_note' => $reviewNote,
                'reviewed_by' => $reviewer->id,
                'reviewed_at' => now('Asia/Jakarta'),
            ]);

            Audit::record('attendance_exception', $ex->id, $decision, $reviewNote);
        });

        if ($decision === 'approved') {
            if ($ex->action === 'in' && $checkinAt !== null) {
                $this->notifyCheckin((int) $ex->user_id, $shift->branch?->code, $checkinAt);
            } elseif ($ex->action === 'out') {
                $this->notifyCheckout((int) $ex->user_id, $checkoutAt);
            }
        }
    }

    public function correct(Attendance $attendance, array $data): void
    {
        $shift = $attendance->shift;
        abort_unless(Access::branch($shift->branch_id), 403);
        abort_if($attendance->user_id === auth()->id() && ! Access::admin(), 403, 'Manajer tidak dapat mengoreksi absensi sendiri.');
        Period::writableShift($shift);

        $checkin = $data['checkin_at'] ?? $attendance->checkin_at;
        $checkout = $data['checkout_at'] ?? $attendance->checkout_at;
        if ($data['status'] === 'absent') {
            $checkin = null;
            $checkout = null;
        }

        $late = $checkin ? max(0, (int) Carbon::parse($shift->start_at, 'Asia/Jakarta')->diffInMinutes(Carbon::parse($checkin, 'Asia/Jakarta'), false)) : 0;
        $isFlexible = (bool) ($attendance->user?->isFlexibleSchedule() ?? false);
        $flags = $attendance->flags ?? [];
        $overtimeMinutes = $checkout
            ? $this->resolveOvertimeMinutes($shift, Carbon::parse($shift->end_at, 'Asia/Jakarta'), Carbon::parse($checkout, 'Asia/Jakarta'), $isFlexible, $flags)
            : 0;

        $values = [
            'status' => $data['status'],
            'checkin_at' => $checkin,
            'checkout_at' => $checkout,
            'late_minutes' => $late,
            'late_units' => Rules::lateUnits($late),
            'overtime_minutes' => $overtimeMinutes,
            'overtime_approved_by' => null,
            'flags' => $flags,
        ];

        $before = $attendance->toArray();
        $attendance->update($values);
        Audit::record('attendance', $attendance->id, 'correction', $data['reason'], $before, $values);

        if (($before['checkin_at'] ?? null) === null && $checkin !== null && $checkout === null && $data['status'] !== 'absent') {
            $this->notifyCheckin((int) $attendance->user_id, $shift->branch?->code, Carbon::parse($checkin, 'Asia/Jakarta'));
        }

        if (($before['checkout_at'] ?? null) === null && ($checkout !== null || $data['status'] === 'absent')) {
            $this->notifyCheckout((int) $attendance->user_id, $checkout ? Carbon::parse($checkout, 'Asia/Jakarta') : null);
        }
    }

    public function approveOvertime(Attendance $attendance, User $approver, string $reason): void
    {
        $shift = $attendance->shift;
        abort_unless(Access::branch($shift->branch_id), 403);
        abort_if($attendance->user_id === $approver->id && ! Access::admin(), 403, 'Manajer tidak dapat menyetujui lembur sendiri.');
        Period::writableShift($shift);
        abort_unless($attendance->checkout_at && $attendance->overtime_minutes > 0, 409);

        $attendance->update(['overtime_approved_by' => $approver->id]);
        Audit::record('attendance', $attendance->id, 'overtime_approve', $reason, null, ['minutes' => $attendance->overtime_minutes]);
    }

    public function createManual(Shift $shift, array $data, User $admin): Attendance
    {
        abort_unless(Access::admin(), 403, 'Hanya Super Admin yang berwenang melakukan entri presensi manual.');

        if (empty($data['force_override_period'])) {
            Period::writableShift($shift);
        }

        $checkin = !empty($data['checkin_at']) ? Carbon::parse($data['checkin_at'], 'Asia/Jakarta')->toDateTimeString() : null;
        $checkout = !empty($data['checkout_at']) ? Carbon::parse($data['checkout_at'], 'Asia/Jakarta')->toDateTimeString() : null;

        if ($data['status'] === 'absent') {
            $checkin = null;
            $checkout = null;
        }

        $late = $checkin ? max(0, (int) Carbon::parse($shift->start_at, 'Asia/Jakarta')->diffInMinutes(Carbon::parse($checkin, 'Asia/Jakarta'), false)) : 0;
        $isFlexible = (bool) ($shift->user?->isFlexibleSchedule() ?? false);
        $overtimeFlags = [];
        $overtimeMinutes = $checkout
            ? $this->resolveOvertimeMinutes($shift, Carbon::parse($shift->end_at, 'Asia/Jakarta'), Carbon::parse($checkout, 'Asia/Jakarta'), $isFlexible, $overtimeFlags)
            : 0;

        $auditFlag = [
            'manual_admin_entry' => true,
            'admin_id' => $admin->id,
            'admin_name' => $admin->name,
            'reason' => $data['reason'],
            'recorded_at' => now('Asia/Jakarta')->toDateTimeString(),
        ];

        $attendance = Attendance::where('shift_id', $shift->id)->first();

        $values = [
            'shift_id' => $shift->id,
            'user_id' => $shift->user_id,
            'status' => $data['status'],
            'checkin_at' => $checkin,
            'checkout_at' => $checkout,
            'late_minutes' => $late,
            'late_units' => Rules::lateUnits($late),
            'overtime_minutes' => $overtimeMinutes,
            'overtime_approved_by' => $overtimeMinutes > 0 ? $admin->id : null,
        ];

        if ($attendance) {
            $flags = array_merge($attendance->flags ?? [], $overtimeFlags, [$auditFlag]);
            $values['flags'] = $flags;
            $before = $attendance->toArray();
            $attendance->update($values);
            Audit::record('attendance', $attendance->id, 'manual_admin_update', $data['reason'], $before, $values);
        } else {
            $values['flags'] = array_merge($overtimeFlags, [$auditFlag]);
            $attendance = Attendance::create($values);
            Audit::record('attendance', $attendance->id, 'manual_admin_create', $data['reason'], null, $values);
        }

        if ($checkin !== null && $checkout === null && $data['status'] !== 'absent') {
            $this->notifyCheckin((int) $shift->user_id, $shift->branch?->code, Carbon::parse($checkin, 'Asia/Jakarta'));
        }

        if ($checkout !== null || $data['status'] === 'absent') {
            $this->notifyCheckout((int) $shift->user_id, $checkout ? Carbon::parse($checkout, 'Asia/Jakarta') : null);
        }

        return $attendance;
    }

    private function notifyCheckin(int $userId, ?string $branchCode, ?Carbon $at = null): void
    {
        $user = User::find($userId);
        if ($user) {
            app(TimeTrackingNotifier::class)->attendance($user, 'in', null, $at, $branchCode);
        }
    }

    private function notifyCheckout(int $userId, ?Carbon $at = null): void
    {
        $user = User::find($userId);
        if ($user) {
            app(TimeTrackingNotifier::class)->attendance($user, 'out', null, $at);
        }
    }

    private function resolveOvertimeMinutes(object $shift, Carbon $shiftEnd, Carbon $actualEnd, bool $isFlexible, array &$flags): int
    {
        $extra = max(0, (int) $shiftEnd->diffInMinutes($actualEnd, false));
        [$overtime, $rawOvertime, $maxDaily] = self::overtimeFromExtra($shift, $extra, $isFlexible);

        if (! $isFlexible && $maxDaily > 0 && $rawOvertime > $maxDaily) {
            $flags[] = 'Lembur melebihi batas legal harian (' . $maxDaily . ' menit), dibatasi ke ' . $maxDaily . ' menit';
        }

        return $overtime;
    }

    private function reject(int $userId, ?int $shiftId, string $action, string $reason, array $evidence, Carbon $now): never
    {
        throw ValidationException::withMessages(['attendance' => $reason . '. Ajukan pengecualian jika perlu.']);
    }

    private function attempt(int $userId, ?int $shiftId, string $action, string $result, ?string $reason, array $evidence, Carbon $now): void
    {
        AttendanceAttempt::create([
            'user_id' => $userId,
            'shift_id' => $shiftId,
            'action' => $action,
            'result' => $result,
            'reason' => $reason,
            'evidence' => json_encode($evidence),
            'server_at' => $now,
        ]);
    }

    private static function distance(float $a, float $b, float $c, float $d): float
    {
        $r = 6371000;
        $lat = deg2rad($c - $a);
        $lon = deg2rad($d - $b);
        $x = sin($lat / 2) ** 2 + cos(deg2rad($a)) * cos(deg2rad($c)) * sin($lon / 2) ** 2;

        return 2 * $r * asin(min(1, sqrt($x)));
    }
}
