<?php

namespace App\Services\StoreCheck;

use App\Models\StoreCheck;
use App\Support\HrgSignature;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\URL;

/**
 * Mengirim kejadian buka/tutup tempat usaha ke agent Lorium (yang meneruskannya ke grup).
 * Ditandatangani HMAC dengan LORIUM_WEBHOOK_SECRET, format sama dengan integrasi HRG lain:
 * X-HRG-Signature = hex HMAC-SHA256("{timestamp}\n{METHOD}\n{path?query}\n{sha256(body)}").
 */
class LoriumNotifier
{
    public static function configured(): bool
    {
        return filled(config('services.lorium.webhook_url')) && filled(config('services.lorium.secret'));
    }

    /**
     * @param  string  $event  store_check.anomaly | store_check.missing | store_check.escalated | store_check.proof_received | store_check.resolved
     */
    public function send(string $event, StoreCheck $check, string $message): bool
    {
        if (! self::configured()) {
            return false;
        }
        $url = (string) config('services.lorium.webhook_url');
        $body = json_encode($this->payload($event, $check, $message), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $parts = parse_url($url);
        $pathQuery = ($parts['path'] ?? '/') . (isset($parts['query']) ? '?' . $parts['query'] : '');
        $headers = HrgSignature::headers((string) config('services.lorium.secret'), 'POST', $pathQuery, $body);

        try {
            $response = Http::timeout(10)->withHeaders($headers + ['X-HRG-Event' => $event])
                ->withBody($body, 'application/json')->post($url);
            if ($response->successful()) {
                $check->forceFill(['lorium_notified_at' => now()])->saveQuietly();

                return true;
            }
            Log::warning('Lorium webhook ditolak', ['status' => $response->status(), 'event' => $event, 'check' => $check->id]);
        } catch (\Throwable $e) {
            Log::warning('Lorium webhook gagal', ['error' => $e->getMessage(), 'event' => $event, 'check' => $check->id]);
        }

        return false;
    }

    /** @return array<string, mixed> */
    public function payload(string $event, StoreCheck $check, string $message): array
    {
        $check->loadMissing(['branch', 'user']);
        $media = function (?string $path, string $kind) use ($check): ?string {
            return $path ? URL::temporarySignedRoute('store-checks.media.signed', now()->addDays(7), ['id' => $check->id, 'kind' => $kind]) : null;
        };

        return [
            'event' => $event,
            'message' => $message,
            'store_check' => [
                'id' => $check->id,
                'type' => $check->type,
                'type_label' => $check->typeLabel(),
                'business_date' => $check->business_date?->toDateString(),
                'branch' => ['id' => $check->branch_id, 'code' => $check->branch?->code, 'name' => $check->branch?->name],
                'reported_by' => $check->user ? ['id' => $check->user->id, 'name' => $check->user->name] : null,
                'on_duty' => app(StoreCheckService::class)->dutyNames($check),
                'ai_status' => $check->ai_status,
                'ai_reason' => $check->ai_reason,
                'anomaly_status' => $check->anomaly_status,
                'proof_deadline_at' => $check->proof_deadline_at?->toIso8601String(),
                'photo_lock_url' => $media($check->photo_lock_path, 'lock'),
                'photo_process_url' => $media($check->photo_process_path, 'process'),
                'video_url' => $check->video_deleted_at ? null : $media($check->video_path, 'video'),
                'proof_url' => $media($check->proof_path, 'proof'),
                'hris_url' => route('store-checks.admin', ['date' => $check->business_date?->toDateString(), 'branch_id' => $check->branch_id]),
                // Lorium mengirim foto bukti dari grup ke alamat ini (POST, ditandatangani HMAC).
                'proof_upload_url' => url("/api/v1/integrations/lorium/store-checks/{$check->id}/proof"),
            ],
        ];
    }
}
