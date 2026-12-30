<?php

use App\Http\Controllers\Api\AdminApiController;
use App\Http\Controllers\Api\AttendanceApiController;
use App\Http\Controllers\Api\AuthApiController;
use App\Http\Controllers\Api\LeaveApiController;
use App\Http\Controllers\Api\PayrollApiController;
use App\Http\Controllers\Api\ProfileApiController;
use App\Http\Controllers\Api\ShiftApiController;
use App\Services\HrGroup\KeycloakSyncService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Mobile REST API Routes (HR Group Enterprise)
|--------------------------------------------------------------------------
| Prefix: /api/v1 (didefinisikan di bootstrap/app.php)
| Keamanan: Bearer Token via Laravel Sanctum
*/

// --- Public Auth Route ---
// Agent Lorium (grup): status laporan buka/tutup tempat usaha dan foto bukti anomali. Ditandatangani HMAC.
Route::get('/integrations/lorium/store-checks/{id}', [\App\Http\Controllers\Api\LoriumStoreCheckController::class, 'show'])->whereNumber('id')->middleware('throttle:60,1');
Route::post('/integrations/lorium/store-checks/{id}/proof', [\App\Http\Controllers\Api\LoriumStoreCheckController::class, 'proof'])->whereNumber('id')->middleware('throttle:30,1');

Route::post('/auth/login', [AuthApiController::class, 'login'])
    ->middleware('throttle:login-api');

// --- Signed Server-to-Server Sync Trigger dari Admin Portal HR Group ---
Route::post('/integration/hrgroup/trigger-sync', function (Request $request, KeycloakSyncService $sync) {
    if (! $sync->verifyIncomingHmac($request)) {
        return response()->json(['success' => false, 'message' => 'Tanda tangan sinkronisasi tidak valid.'], 401);
    }

    if (! $sync->configured()) {
        return response()->json([
            'success' => false,
            'message' => 'HRG_PORTAL_URL atau HRG_SYNC_SECRET belum diatur di server HRD.',
        ], 400);
    }

    $result = $sync->syncAll();

    return response()->json([
        'success' => $result['ok'],
        'data' => $result,
    ], $result['ok'] ? 200 : 502);
})->middleware('throttle:10,1');

// --- Protected Routes (Sanctum + Active User) ---
Route::middleware(['auth:sanctum', 'active', 'must.change.password'])->group(function () {

    // Auth Management
    Route::prefix('auth')->group(function () {
        Route::post('/logout', [AuthApiController::class, 'logout']);
        Route::get('/me', [AuthApiController::class, 'me']);
        Route::post('/device', [AuthApiController::class, 'registerDevice']);
        Route::post('/device/reset', [AuthApiController::class, 'resetDevice'])->middleware('throttle:5,1,device-reset');
        Route::post('/password', [AuthApiController::class, 'changePassword'])->middleware('throttle:5,1,change-password');
        Route::post('/refresh', [AuthApiController::class, 'refresh']);
    });

    // Profile Karyawan & Onboarding / Dokumen
    Route::prefix('profile')->group(function () {
        Route::get('/', [ProfileApiController::class, 'profile']);
        Route::patch('/', [ProfileApiController::class, 'update']);
        Route::get('/today', [ProfileApiController::class, 'today']);
        Route::get('/documents', [ProfileApiController::class, 'documents']);
        Route::get('/documents/{id}', [ProfileApiController::class, 'documentDetail']);
        Route::post('/documents/{id}/sign', [ProfileApiController::class, 'signDocument']);
        Route::get('/team', [ProfileApiController::class, 'teamStructure']);
        Route::get('/onboarding', [ProfileApiController::class, 'onboardingStatus']);
        Route::post('/onboarding/sign-offer', [ProfileApiController::class, 'onboardingSignOffer']);
        Route::post('/onboarding/sign-nda', [ProfileApiController::class, 'onboardingSignNda']);
        Route::post('/onboarding/upload-ktp', [ProfileApiController::class, 'onboardingUploadKtp']);
        Route::post('/onboarding/submit-liveness', [ProfileApiController::class, 'onboardingSubmitLiveness']);
    });

    // Presensi & QR
    Route::prefix('attendance')->group(function () {
        Route::post('/checkin', [AttendanceApiController::class, 'checkIn'])->middleware('throttle:20,1,attendance-checkin');
        Route::post('/checkout', [AttendanceApiController::class, 'checkOut'])->middleware('throttle:20,1,attendance-checkout');
        Route::get('/history', [AttendanceApiController::class, 'history']);
        Route::get('/qr', [AttendanceApiController::class, 'qrCode']);
        Route::post('/{id}/exception', [AttendanceApiController::class, 'exception']);
    });

    // Jadwal Shift
    Route::prefix('shifts')->group(function () {
        Route::get('/', [ShiftApiController::class, 'index']);
        Route::get('/calendar', [ShiftApiController::class, 'calendar']);
        Route::get('/open-slots', [ShiftApiController::class, 'openSlots']);
        Route::get('/colleagues', [ShiftApiController::class, 'colleagues']);
        Route::get('/exchanges', [ShiftApiController::class, 'exchanges']);
        Route::post('/exchanges/open-slot', [ShiftApiController::class, 'exchangeOpenSlot']);
        Route::post('/exchanges/{id}/peer-respond', [ShiftApiController::class, 'exchangePeerRespond']);
        Route::post('/exchanges/{id}/review', [ShiftApiController::class, 'exchangeReview']);
        Route::post('/exchanges/{id}/cancel', [ShiftApiController::class, 'exchangeCancel']);
        Route::post('/{id}/exchange', [ShiftApiController::class, 'exchangeStore']);
        Route::post('/{id}/reassign', [ShiftApiController::class, 'directReassign']);
        Route::get('/{id}', [ShiftApiController::class, 'show']);
        Route::post('/', [ShiftApiController::class, 'store']);
        Route::match(['put', 'patch'], '/{id}', [ShiftApiController::class, 'update']);
        Route::post('/{id}/approve', [ShiftApiController::class, 'approve']);
        Route::delete('/{id}', [ShiftApiController::class, 'destroy']);
    });

    // Pengajuan Izin & Cuti
    Route::prefix('leave')->group(function () {
        Route::get('/types', [LeaveApiController::class, 'types']);
        Route::get('/', [LeaveApiController::class, 'index']);
        Route::post('/', [LeaveApiController::class, 'store']);
        Route::get('/{id}', [LeaveApiController::class, 'show']);
        Route::post('/{id}/exchange', [LeaveApiController::class, 'exchange']);
        Route::get('/{id}/certificate', [LeaveApiController::class, 'certificate']);
        Route::post('/{id}/review', [LeaveApiController::class, 'review']);
        Route::delete('/{id}', [LeaveApiController::class, 'destroy']);
    });

    // Slip Gaji & Payroll
    Route::prefix('payroll')->group(function () {
        Route::get('/slip', [PayrollApiController::class, 'mySlip']);
        Route::get('/slip/{userId}', [PayrollApiController::class, 'slip']);
        Route::get('/summary', [PayrollApiController::class, 'summary']);
    });

    // Master Data & Administrasi
    Route::prefix('admin')->group(function () {
        Route::get('/employees', [AdminApiController::class, 'employees']);
        Route::get('/branches', [AdminApiController::class, 'branches']);
    });
});
