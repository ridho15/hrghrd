<?php

namespace App\Support;

use Symfony\Component\HttpFoundation\IpUtils;

/**
 * "Tersambung ke WiFi kantor" diperiksa lewat alamat IP publik: HP yang memakai
 * WiFi kantor keluar ke internet lewat IP kantor, HP dengan data seluler tidak.
 * Daftar IP per cabang (pisahkan dengan koma atau baris baru; boleh CIDR).
 */
final class OfficeNetwork
{
    /**
     * @return array<int, string>
     */
    public static function parse(?string $list): array
    {
        return array_values(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) $list) ?: [])));
    }

    public static function isValidEntry(string $entry): bool
    {
        [$ip, $mask] = array_pad(explode('/', $entry, 2), 2, null);
        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            return false;
        }

        return $mask === null || (ctype_digit($mask) && (int) $mask <= (str_contains($ip, ':') ? 128 : 32));
    }

    public static function allows(object $branch, ?string $ip): bool
    {
        if (! ($branch->network_required ?? false)) {
            return true;
        }
        $entries = self::parse($branch->network_ips ?? null);
        if ($entries === []) {
            return true; // belum diisi: jangan kunci semua karyawan
        }

        return $ip !== null && IpUtils::checkIp($ip, $entries);
    }
}
