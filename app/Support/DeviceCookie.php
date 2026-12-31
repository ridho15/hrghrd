<?php

namespace App\Support;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * Pengelola cookie identitas perangkat (`hrd_device`) agar alur login lokal
 * dan SSO memakai aturan cookie yang sama.
 */
final class DeviceCookie
{
    public const NAME = 'hrd_device';

    public const MINUTES = 60 * 24 * 365;

    public static function attach(RedirectResponse $response, Request $request, ?string $inputToken = null): RedirectResponse
    {
        $existingCookie = (string) $request->cookie(self::NAME);
        $deviceToken = $existingCookie !== '' ? $existingCookie : trim((string) ($inputToken ?? ''));

        if ($deviceToken === '') {
            $deviceToken = Str::random(48);
        }

        if ($existingCookie !== $deviceToken) {
            return $response->cookie(self::NAME, $deviceToken, self::MINUTES, '/', null, $request->isSecure(), true, false, 'Lax');
        }

        return $response;
    }
}
