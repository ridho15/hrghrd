<?php

namespace App\Http\Requests\Attendance;

use App\Services\TimeTrackingNotifier;
use Illuminate\Foundation\Http\FormRequest;

class AttendanceActRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check() && (bool) auth()->user()->active;
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('qr_code')) {
            $raw = strtoupper(trim((string) $this->input('qr_code')));
            $token = str_contains($raw, ':') ? (explode(':', $raw)[1] ?? $raw) : $raw;
            $this->merge([
                'qr_code' => $token,
                // QR dari komputer bersama: "CABANG:KODE:DEV-XXXX" (lihat TimeTrackingNotifier).
                'kiosk_device' => TimeTrackingNotifier::deviceFromQr($raw),
            ]);
        }
    }

    public function rules(): array
    {
        return [
            'action' => 'required|in:in,out',
            'qr_code' => 'required|string|max:20',
            'challenge' => 'nullable|string',
            'latitude' => 'nullable|numeric|between:-90,90',
            'longitude' => 'nullable|numeric|between:-180,180',
            'accuracy' => 'nullable|numeric|min:0|max:10000',
            'device_token' => 'nullable|string|max:255',
            'kiosk_device' => 'nullable|string|max:16',
            // Selfie dari kamera (data URL JPEG, maks sekitar 4 MB) dan waktu jepret di HP (ms).
            'selfie' => 'nullable|string|max:6000000',
            'selfie_captured_at' => 'nullable|numeric',
        ];
    }

    public function messages(): array
    {
        return [
            'action.required' => 'Aksi presensi (check-in/check-out) wajib ditentukan.',
            'action.in' => 'Tindakan presensi tidak valid.',
            'qr_code.required' => 'Kode QR cabang wajib dipindai.',
            'latitude.between' => 'Koordinat lintang di luar batas valid.',
            'longitude.between' => 'Koordinat bujur di luar batas valid.',
        ];
    }
}
