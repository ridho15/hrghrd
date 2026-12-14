<?php

namespace App\Services;

use App\Models\AttendanceSelfie;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Pemeriksaan selfie check-in. Ini heuristik, bukan pengenalan wajah: tujuannya
 * menolak yang jelas curang dan menandai yang mencurigakan untuk ditinjau admin.
 *
 * Ditolak langsung:
 * - bukan gambar JPEG/PNG yang valid, atau ukuran di luar batas;
 * - berkas yang sama persis sudah pernah dipakai (foto lama dikirim ulang).
 *
 * Ditandai "mencurigakan" (absen tetap tercatat, admin diberi tahu):
 * - sangat mirip dengan selfie karyawan itu sebelumnya (sidik gambar perseptual),
 *   tanda foto lama atau memotret layar;
 * - gambar hampir polos/terlalu gelap/terlalu terang (kamera ditutup);
 * - membawa metadata kamera EXIF (jepretan halaman absen tidak membawanya,
 *   jadi kemungkinan berkas dari galeri);
 * - waktu jepret di HP berbeda jauh dari waktu server.
 */
class SelfieGuard
{
    public const DISK = 'local';

    private const MAX_BYTES = 4 * 1024 * 1024;

    private const MIN_SIDE = 240;

    /**
     * Ambil byte gambar dari data URL/base64 (web, aplikasi) atau berkas unggahan (aplikasi).
     */
    public static function bytesFrom(mixed $input): ?string
    {
        if ($input instanceof UploadedFile) {
            return $input->isValid() ? (string) file_get_contents($input->getRealPath()) : null;
        }
        if (! is_string($input) || $input === '') {
            return null;
        }
        if (str_starts_with($input, 'data:')) {
            $input = substr($input, strpos($input, ',') + 1);
        }
        $bytes = base64_decode($input, true);

        return $bytes === false ? null : $bytes;
    }

    /**
     * @return array{reject: ?string, flags: array<int, string>, sha256: string, phash: ?string, ext: string}
     */
    public function analyze(string $bytes, int $userId, ?string $clientCapturedAt = null): array
    {
        $sha = hash('sha256', $bytes);
        $result = ['reject' => null, 'flags' => [], 'sha256' => $sha, 'phash' => null, 'ext' => 'jpg'];

        if (strlen($bytes) < 2000 || strlen($bytes) > self::MAX_BYTES) {
            $result['reject'] = 'Foto selfie tidak valid (ukuran berkas). Ambil ulang foto';

            return $result;
        }
        $info = @getimagesizefromstring($bytes);
        if (! $info || ! in_array($info[2] ?? null, [IMAGETYPE_JPEG, IMAGETYPE_PNG], true)) {
            $result['reject'] = 'Foto selfie tidak valid. Ambil ulang foto dengan kamera';

            return $result;
        }
        $result['ext'] = $info[2] === IMAGETYPE_PNG ? 'png' : 'jpg';
        if (min($info[0], $info[1]) < self::MIN_SIDE) {
            $result['flags'][] = 'low_resolution';
        }

        if (AttendanceSelfie::where('sha256', $sha)->exists()) {
            $result['reject'] = 'Foto selfie ini sudah pernah dipakai. Ambil foto baru langsung dari kamera';

            return $result;
        }

        if ($info[2] === IMAGETYPE_JPEG && str_contains(substr($bytes, 0, 128), 'Exif')) {
            $result['flags'][] = 'has_exif';
        }

        if ($clientCapturedAt !== null && is_numeric($clientCapturedAt)) {
            $skew = abs(now()->getTimestampMs() - (int) $clientCapturedAt) / 1000;
            if ($skew > 120) {
                $result['flags'][] = 'clock_skew';
            }
        }

        if (! function_exists('imagecreatefromstring')) {
            $result['flags'][] = 'analysis_unavailable';

            return $result;
        }
        $img = @imagecreatefromstring($bytes);
        if (! $img) {
            $result['reject'] = 'Foto selfie tidak bisa dibaca. Ambil ulang foto';

            return $result;
        }

        [$mean, $stddev] = $this->luminance($img);
        if ($stddev < 12) {
            $result['flags'][] = 'uniform_image';
        } elseif ($mean < 35) {
            $result['flags'][] = 'too_dark';
        } elseif ($mean > 235) {
            $result['flags'][] = 'too_bright';
        }

        $result['phash'] = $this->averageHash($img);
        imagedestroy($img);

        $recent = AttendanceSelfie::where('user_id', $userId)->whereNotNull('phash')
            ->latest('id')->limit(30)->pluck('phash');
        foreach ($recent as $previous) {
            if (self::hamming($result['phash'], $previous) <= 4) {
                $result['flags'][] = 'near_duplicate';
                break;
            }
        }

        return $result;
    }

    public function store(string $bytes, string $ext): string
    {
        $path = 'attendance/selfies/' . now('Asia/Jakarta')->format('Y/m') . '/' . Str::random(40) . '.' . $ext;
        Storage::disk(self::DISK)->put($path, $bytes);

        return $path;
    }

    /**
     * @return array{0: float, 1: float}
     */
    private function luminance(\GdImage $img): array
    {
        $small = imagecreatetruecolor(32, 32);
        imagecopyresampled($small, $img, 0, 0, 0, 0, 32, 32, imagesx($img), imagesy($img));
        $values = [];
        for ($y = 0; $y < 32; $y++) {
            for ($x = 0; $x < 32; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                $values[] = 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
            }
        }
        imagedestroy($small);
        $mean = array_sum($values) / count($values);
        $var = array_sum(array_map(fn ($v) => ($v - $mean) ** 2, $values)) / count($values);

        return [$mean, sqrt($var)];
    }

    /**
     * Sidik gambar 64-bit (average hash 8x8, hitam putih), dalam 16 karakter heksadesimal.
     */
    private function averageHash(\GdImage $img): string
    {
        $small = imagecreatetruecolor(8, 8);
        imagecopyresampled($small, $img, 0, 0, 0, 0, 8, 8, imagesx($img), imagesy($img));
        $values = [];
        for ($y = 0; $y < 8; $y++) {
            for ($x = 0; $x < 8; $x++) {
                $rgb = imagecolorat($small, $x, $y);
                $values[] = 0.299 * (($rgb >> 16) & 0xFF) + 0.587 * (($rgb >> 8) & 0xFF) + 0.114 * ($rgb & 0xFF);
            }
        }
        imagedestroy($small);
        $mean = array_sum($values) / 64;
        $hex = '';
        foreach (array_chunk($values, 4) as $nibble) {
            $n = 0;
            foreach ($nibble as $v) {
                $n = ($n << 1) | ($v >= $mean ? 1 : 0);
            }
            $hex .= dechex($n);
        }

        return $hex;
    }

    public static function hamming(string $a, string $b): int
    {
        $d = 0;
        for ($i = 0; $i < 16; $i++) {
            $d += substr_count(decbin(hexdec($a[$i]) ^ hexdec($b[$i])), '1');
        }

        return $d;
    }
}
