<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Services\AttendanceService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class KioskController extends Controller
{
    /**
     * Menampilkan halaman Kiosk QR mandiri tanpa menu navigasi.
     *
     * Query `device` (opsional): kode komputer bersama dari Time Tracking. QR yang
     * tampil lalu membawa kode itu sehingga absen masuk di komputer ini sekaligus
     * menandai siapa yang memakainya.
     *
     * @param string|null $code Kode atau ID cabang (opsional)
     * @return View
     */
    public function show(Request $request, ?string $code = null): View
    {
        $device = self::deviceCode($request);
        $branches = Branch::where('active', true)->orderBy('name')->get();
        abort_if($branches->isEmpty(), 404, 'Belum ada cabang aktif yang terdaftar.');

        $branch = null;
        if ($code !== null) {
            $branch = $branches->first(function (Branch $b) use ($code): bool {
                return strcasecmp($b->code, $code) === 0 || (string) $b->id === (string) $code;
            });
        }

        $branch = $branch ?: $branches->first();

        return view('kiosk-qr', compact('branch', 'branches', 'device'));
    }

    /**
     * Kode komputer bersama dari query `device`, atau null bila kosong/tidak valid.
     */
    private static function deviceCode(Request $request): ?string
    {
        $device = strtoupper(trim((string) $request->query('device', '')));

        return preg_match('/^[A-Z0-9]{4,16}$/', $device) === 1 ? $device : null;
    }

    /**
     * Menyediakan data kode QR cabang yang berotasi otomatis setiap 3 menit (180 detik).
     *
     * @param string $code Kode atau ID cabang
     * @return JsonResponse
     */
    public function code(Request $request, string $code): JsonResponse
    {
        $device = self::deviceCode($request);
        $branch = Branch::where('active', true)
            ->where(function ($q) use ($code): void {
                $q->where('code', $code)->orWhere('id', $code);
            })
            ->firstOrFail();

        $interval = AttendanceService::QR_INTERVAL_SECONDS;
        $slot = intdiv(now()->timestamp, $interval);
        $qrCode = AttendanceService::qr($branch, $slot);
        $expiresAt = ($slot + 1) * $interval;
        $expiresIn = max(0, $expiresAt - now()->timestamp);

        return response()->json([
            'success' => true,
            'code' => $qrCode,
            // Komputer bersama: "CABANG:KODE:DEV-XXXX"; pemindai lama tetap membaca bagian kedua.
            'qr_payload' => $device ? "{$branch->code}:{$qrCode}:DEV-{$device}" : $qrCode,
            'device' => $device,
            'expires_at' => $expiresAt,
            'expires_in' => $expiresIn,
            'branch' => [
                'id' => $branch->id,
                'code' => $branch->code,
                'name' => $branch->name,
            ],
        ]);
    }
}
