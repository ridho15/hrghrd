<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\StoreCheck;
use App\Services\StoreCheck\LoriumNotifier;
use App\Services\StoreCheck\StoreCheckService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * Pintu masuk agent Lorium: membaca status laporan dan mengirim foto bukti yang
 * dikirim karyawan di grup. Setiap permintaan wajib ditandatangani HMAC dengan
 * LORIUM_WEBHOOK_SECRET (format sama dengan pesan keluar):
 *   X-HRG-Timestamp: unix detik (selisih maks 5 menit)
 *   X-HRG-Signature: hex HMAC-SHA256("{ts}\n{METHOD}\n{path?query}\n{sha256(body)}")
 */
class LoriumStoreCheckController extends Controller
{
    public function show(Request $request, int $id, LoriumNotifier $lorium): JsonResponse
    {
        if ($error = $this->verify($request)) {
            return $error;
        }
        $check = StoreCheck::findOrFail($id);

        return response()->json(['success' => true, 'data' => $lorium->payload('store_check.status', $check, '')['store_check']]);
    }

    public function proof(Request $request, int $id, StoreCheckService $service): JsonResponse
    {
        if ($error = $this->verify($request)) {
            return $error;
        }
        $check = StoreCheck::findOrFail($id);
        $photo = $request->file('photo') ?: $request->input('photo');
        if (! $photo) {
            return response()->json(['success' => false, 'error' => 'photo_required', 'message' => 'Kirim foto bukti (file "photo" atau base64).'], 422);
        }
        $by = trim((string) $request->input('sent_by', 'Grup (Lorium)')) ?: 'Grup (Lorium)';

        try {
            $check = $service->submitProof($check, $photo, 'lorium', $by);
        } catch (\Illuminate\Validation\ValidationException $e) {
            return response()->json(['success' => false, 'error' => 'validation_failed', 'message' => collect($e->errors())->flatten()->first()], 422);
        }

        return response()->json([
            'success' => true,
            'anomaly_status' => $check->anomaly_status,
            'proof_ai_status' => $check->proof_ai_status,
            'proof_ai_reason' => $check->proof_ai_reason,
        ]);
    }

    private function verify(Request $request): ?JsonResponse
    {
        $secret = (string) config('services.lorium.secret');
        if ($secret === '') {
            return response()->json(['success' => false, 'error' => 'lorium_not_configured'], 503);
        }
        $ts = (string) $request->header('X-HRG-Timestamp', '');
        $sig = strtolower((string) $request->header('X-HRG-Signature', ''));
        if (! ctype_digit($ts) || abs(time() - (int) $ts) > 300) {
            return response()->json(['success' => false, 'error' => 'stale_signature'], 401);
        }
        $pathQuery = '/' . ltrim($request->path(), '/') . ($request->getQueryString() !== null ? '?' . $request->getQueryString() : '');
        $canonical = $ts . "\n" . strtoupper($request->method()) . "\n" . $pathQuery . "\n" . hash('sha256', (string) $request->getContent());
        if ($sig === '' || ! hash_equals(hash_hmac('sha256', $canonical, $secret), $sig)) {
            return response()->json(['success' => false, 'error' => 'invalid_signature'], 401);
        }
        if (! $request->isMethod('GET') && ! Cache::add('lorium-sig:' . $sig, 1, 600)) {
            return response()->json(['success' => false, 'error' => 'replayed_signature'], 401);
        }

        return null;
    }
}
