<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\Position;
use App\Models\User;
use App\Support\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class LookupController extends Controller
{
    /**
     * Pencarian asinkron karyawan ter-scope peran & cabang (untuk AsyncSearchSelect).
     */
    public function employees(Request $request): JsonResponse
    {
        $user = $request->user();
        $q = trim((string) $request->query('q', ''));
        $limit = min(max((int) $request->query('limit', 20), 1), 30);
        $branchId = (int) $request->query('branch_id', 0);

        $query = User::with(['branch', 'position'])
            ->where('active', true)
            ->when($request->boolean('exclude_candidate'), fn ($sub) => $sub->where('employment_status', '!=', 'candidate'))
            ->when(! Access::manager(), fn ($sub) => $sub->where('id', $user->id))
            ->when(Access::manager() && Access::listBranchIds() !== null, fn ($sub) => $sub->whereIn('branch_id', Access::listBranchIds() ?: [-1]))
            ->when($branchId > 0 && Access::branch($branchId), fn ($sub) => $sub->where('branch_id', $branchId))
            ->when($q !== '', function ($sub) use ($q) {
                $qUser = ltrim($q, '@');
                $sub->where(function ($w) use ($q, $qUser) {
                    $w->where('name', 'like', "%{$q}%")
                        ->orWhere('email', 'like', "%{$q}%")
                        ->orWhere('username', 'like', "%{$qUser}%");
                });
            })
            ->orderBy('name')
            ->limit($limit);

        $results = $query->get()->map(fn (User $u) => [
            'value' => (string) $u->id,
            'label' => $u->name,
            'sublabel' => trim(implode(' • ', array_filter([
                $u->username ? '@' . $u->username : null,
                $u->position?->name ?? 'Staf',
                $u->branch?->name,
            ]))),
            'branch_id' => $u->branch_id ? (string) $u->branch_id : null,
        ])->values();

        return response()->json(['results' => $results]);
    }

    /**
     * Pencarian asinkron cabang ter-scope peran & brand.
     */
    public function branches(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $limit = min(max((int) $request->query('limit', 20), 1), 30);
        $brandId = (int) $request->query('brand_id', 0);
        $scopedIds = Access::listBranchIds();

        $query = Branch::with('brand')
            ->when($scopedIds !== null, fn ($sub) => $sub->whereIn('id', $scopedIds ?: [-1]))
            ->when($brandId > 0 && Access::admin(), fn ($sub) => $sub->where('brand_id', $brandId))
            ->when($request->boolean('exclude_test'), fn ($sub) => $sub->where('is_test', false))
            ->when($q !== '', function ($sub) use ($q) {
                $sub->where(function ($w) use ($q) {
                    $w->where('name', 'like', "%{$q}%")
                        ->orWhere('code', 'like', "%{$q}%");
                });
            })
            ->orderBy('name')
            ->limit($limit);

        $results = $query->get()->map(fn (Branch $b) => [
            'value' => (string) $b->id,
            'label' => $b->name,
            'sublabel' => trim(implode(' · ', array_filter([
                $b->code ? 'Kode: ' . $b->code : null,
                $b->brand?->name,
            ]))),
        ])->values();

        return response()->json(['results' => $results]);
    }

    /**
     * Pencarian asinkron jabatan / posisi.
     */
    public function positions(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $limit = min(max((int) $request->query('limit', 20), 1), 30);

        $results = Position::query()
            ->when($q !== '', fn ($sub) => $sub->where('name', 'like', "%{$q}%"))
            ->orderBy('name')
            ->limit($limit)
            ->get()
            ->map(fn (Position $p) => [
                'value' => (string) $p->id,
                'label' => $p->name,
                'sublabel' => '',
            ])->values();

        return response()->json(['results' => $results]);
    }

    /**
     * Pencarian asinkron brand / anak usaha.
     */
    public function brands(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        $limit = min(max((int) $request->query('limit', 20), 1), 30);

        $results = Brand::query()
            ->where('active', true)
            ->when($q !== '', function ($sub) use ($q) {
                $sub->where(function ($w) use ($q) {
                    $w->where('name', 'like', "%{$q}%")
                        ->orWhere('code', 'like', "%{$q}%");
                });
            })
            ->orderBy('name')
            ->limit($limit)
            ->get()
            ->map(fn (Brand $b) => [
                'value' => (string) $b->id,
                'label' => $b->name,
                'sublabel' => $b->code ? 'Kode: ' . $b->code : '',
            ])->values();

        return response()->json(['results' => $results]);
    }

    private const OLC_ALPHABET = '23456789CFGHJMPQRVWX';

    private const OLC_PAIR_RESOLUTIONS = [20.0, 1.0, 0.05, 0.0025, 0.000125];

    /**
     * Pencarian alamat/lokasi peta melalui proxy server-side ke Nominatim OpenStreetMap
     * agar patuh CSP ('self'), membawa User-Agent resmi, dan mendukung Google Plus Code,
     * normalisasi singkatan alamat Indonesia, serta input koordinat langsung.
     */
    public function geocode(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['results' => []]);
        }

        $q = mb_substr($q, 0, 150);
        $cacheKey = 'hrg_geocode_v2_' . sha1(mb_strtolower($q));

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return response()->json(['results' => $cached]);
        }

        $direct = $this->parseDirectCoordinates($q);
        if ($direct !== null) {
            return response()->json(['results' => [$direct]]);
        }

        try {
            $plusCodeQuery = $this->parsePlusCodeQuery($q);
            if ($plusCodeQuery !== null) {
                $results = $this->resolvePlusCodeSearch($plusCodeQuery['code'], $plusCodeQuery['locality']);
            } else {
                $results = $this->searchNominatimWithFallback($q);
            }

            if ($results !== []) {
                Cache::put($cacheKey, $results, now()->addMinutes(5));
            }

            return response()->json(['results' => $results]);
        } catch (\RuntimeException $e) {
            return response()->json([
                'results' => [],
                'message' => 'Layanan pencarian lokasi sedang sibuk. Silakan coba lagi atau geser pin langsung di peta.',
            ], 502);
        } catch (Throwable $e) {
            Log::warning('Gagal menghubungi layanan geocoding.', ['error' => $e->getMessage()]);

            return response()->json([
                'results' => [],
                'message' => 'Layanan pencarian lokasi sedang tidak dapat dijangkau. Geser pin langsung di peta atau coba lagi sebentar lagi.',
            ], 502);
        }
    }

    /**
     * @return array<string, mixed>|null
     */
    private function parseDirectCoordinates(string $q): ?array
    {
        if (! preg_match('/^(-?\d{1,2}(?:\.\d+)?)\s*[,;\s]\s*(-?\d{1,3}(?:\.\d+)?)$/', $q, $m)) {
            return null;
        }

        $lat = (float) $m[1];
        $lng = (float) $m[2];
        if ($lat < -90.0 || $lat > 90.0 || $lng < -180.0 || $lng > 180.0) {
            return null;
        }

        $latRounded = round($lat, 6);
        $lngRounded = round($lng, 6);

        return [
            'label' => 'Koordinat Langsung',
            'sublabel' => "{$latRounded}, {$lngRounded}",
            'display_name' => "{$latRounded}, {$lngRounded}",
            'lat' => $latRounded,
            'lng' => $lngRounded,
        ];
    }

    /**
     * @return array{code: string, locality: string}|null
     */
    private function parsePlusCodeQuery(string $q): ?array
    {
        $pattern = '/(?:^|[\s,])([23456789CFGHJMPQRVWX]{2,8}\+[23456789CFGHJMPQRVWX]{0,3})(?=$|[\s,])/i';
        if (! preg_match($pattern, $q, $m, PREG_OFFSET_CAPTURE)) {
            return null;
        }

        $code = strtoupper($m[1][0]);
        $plusPos = strpos($code, '+');
        if ($plusPos === false || $plusPos % 2 !== 0) {
            return null;
        }

        $before = substr($q, 0, $m[1][1]);
        $after = substr($q, $m[1][1] + strlen($m[1][0]));
        $locality = trim(preg_replace('/\s+/', ' ', trim($before . ' ' . $after)), " \t\n\r\0\x0B,");

        return [
            'code' => $code,
            'locality' => $locality,
        ];
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function resolvePlusCodeSearch(string $code, string $locality): array
    {
        $plusPos = strpos($code, '+');
        if ($plusPos === 8) {
            $decoded = $this->decodePlusCode($code);
            if ($decoded === null) {
                return [];
            }

            $sub = $locality !== '' ? $locality : "{$decoded['lat']}, {$decoded['lng']}";

            return [[
                'label' => "Plus Code {$code}",
                'sublabel' => $sub,
                'display_name' => $locality !== '' ? "{$code} — {$locality}" : $code,
                'lat' => $decoded['lat'],
                'lng' => $decoded['lng'],
            ]];
        }

        if ($locality === '') {
            return [];
        }

        $localityResults = $this->searchNominatimWithFallback($locality);
        if ($localityResults === []) {
            return [];
        }

        $ref = $localityResults[0];
        $fullCode = $this->recoverFullPlusCode($code, (float) $ref['lat'], (float) $ref['lng']);
        if ($fullCode === null) {
            return $localityResults;
        }

        $decoded = $this->decodePlusCode($fullCode);
        if ($decoded === null) {
            return $localityResults;
        }

        $placeLabel = trim((string) ($ref['display_name'] ?? $locality));
        $primary = [
            'label' => "Plus Code {$code}",
            'sublabel' => $placeLabel,
            'display_name' => "{$code} ({$fullCode}) — {$placeLabel}",
            'lat' => $decoded['lat'],
            'lng' => $decoded['lng'],
        ];

        return array_merge([$primary], array_slice($localityResults, 0, 2));
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function searchNominatimWithFallback(string $q): array
    {
        $normalized = $this->normalizeIndonesianAddress($q);
        $primaryQuery = $normalized !== '' ? $normalized : $q;

        $results = $this->fetchNominatim($primaryQuery);
        if ($results !== []) {
            return $results;
        }

        if (mb_strtolower($primaryQuery) !== mb_strtolower($q)) {
            return $this->fetchNominatim($q);
        }

        return [];
    }

    private function normalizeIndonesianAddress(string $q): string
    {
        $replacements = [
            '/\bSel\./i' => 'Selatan',
            '/\bUt\./i' => 'Utara',
            '/\bTim\./i' => 'Timur',
            '/\bBar\./i' => 'Barat',
            '/\bPus\./i' => 'Pusat',
            '/\bTeng\./i' => 'Tengah',
            '/\bKec\./i' => 'Kecamatan',
            '/\bKel\./i' => 'Kelurahan',
            '/\bKab\./i' => 'Kabupaten',
            '/\bJl\./i' => 'Jalan',
            '/\bKota\s+(Jakarta\b)/i' => '$1',
        ];

        $normalized = preg_replace(array_keys($replacements), array_values($replacements), $q) ?? $q;

        return trim(preg_replace('/\s+/', ' ', $normalized) ?? $normalized);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function fetchNominatim(string $q): array
    {
        $response = Http::connectTimeout(3)
            ->timeout(6)
            ->withHeaders([
                'User-Agent' => 'HRGroup-HRIS/1.0 (https://hrd.hrgroup.id)',
                'Accept-Language' => 'id,en',
            ])
            ->get('https://nominatim.openstreetmap.org/search', [
                'format' => 'jsonv2',
                'addressdetails' => 1,
                'limit' => 5,
                'q' => $q,
            ]);

        if (! $response->successful()) {
            Log::warning('Geocoding Nominatim gagal merespons.', ['status' => $response->status()]);
            throw new \RuntimeException('Nominatim HTTP ' . $response->status());
        }

        $raw = $response->json();
        if (! is_array($raw)) {
            return [];
        }

        return collect($raw)
            ->filter(fn ($item) => is_array($item) && isset($item['lat'], $item['lon']))
            ->take(5)
            ->map(function (array $item): array {
                $displayName = trim((string) ($item['display_name'] ?? ''));
                $parts = array_values(array_filter(array_map('trim', explode(',', $displayName))));
                $shortLabel = trim((string) ($item['name'] ?? ''));
                if ($shortLabel === '') {
                    $shortLabel = $parts[0] ?? $displayName;
                }
                $sublabel = count($parts) > 1 ? implode(', ', array_slice($parts, 1, 3)) : '';

                return [
                    'label' => $shortLabel !== '' ? $shortLabel : $displayName,
                    'sublabel' => $sublabel,
                    'display_name' => $displayName,
                    'lat' => round((float) $item['lat'], 6),
                    'lng' => round((float) $item['lon'], 6),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    private function decodePlusCode(string $fullCode): ?array
    {
        $clean = strtoupper(str_replace('+', '', $fullCode));
        $len = strlen($clean);
        if ($len < 2 || $len > 15) {
            return null;
        }

        $latLo = 0.0;
        $lngLo = 0.0;
        $latRes = 400.0;
        $lngRes = 400.0;

        $pairChars = min($len, 10);
        for ($i = 0; $i < $pairChars; $i += 2) {
            $latRes /= 20.0;
            $lngRes /= 20.0;
            $latVal = strpos(self::OLC_ALPHABET, $clean[$i]);
            $lngVal = isset($clean[$i + 1]) ? strpos(self::OLC_ALPHABET, $clean[$i + 1]) : false;
            if ($latVal === false || $lngVal === false) {
                return null;
            }
            $latLo += $latVal * $latRes;
            $lngLo += $lngVal * $lngRes;
        }

        for ($i = 10; $i < $len; $i++) {
            $val = strpos(self::OLC_ALPHABET, $clean[$i]);
            if ($val === false) {
                return null;
            }
            $latRes /= 5.0;
            $lngRes /= 4.0;
            $latLo += intdiv($val, 4) * $latRes;
            $lngLo += ($val % 4) * $lngRes;
        }

        $latCenter = ($latLo - 90.0) + ($latRes / 2.0);
        $lngCenter = ($lngLo - 180.0) + ($lngRes / 2.0);

        return [
            'lat' => round($latCenter, 6),
            'lng' => round($lngCenter, 6),
        ];
    }

    private function recoverFullPlusCode(string $shortCode, float $refLat, float $refLng): ?string
    {
        $plusPos = strpos($shortCode, '+');
        if ($plusPos === false || $plusPos >= 8 || $plusPos % 2 !== 0) {
            return null;
        }

        $paddingLength = 8 - $plusPos;
        $resolution = self::OLC_PAIR_RESOLUTIONS[intdiv($paddingLength, 2) - 1] ?? null;
        if ($resolution === null) {
            return null;
        }

        $lat = max(-90.0, min(89.999999, $refLat)) + 90.0;
        $lng = max(-180.0, min(179.999999, $refLng)) + 180.0;

        $prefix = '';
        $step = 20.0;
        for ($i = 0; $i < intdiv($paddingLength, 2); $i++) {
            $latDigit = (int) floor($lat / $step);
            $lngDigit = (int) floor($lng / $step);
            $lat -= $latDigit * $step;
            $lng -= $lngDigit * $step;
            $prefix .= self::OLC_ALPHABET[$latDigit] . self::OLC_ALPHABET[$lngDigit];
            $step /= 20.0;
        }

        $recovered = $prefix . strtoupper($shortCode);
        $decoded = $this->decodePlusCode($recovered);
        if ($decoded === null) {
            return null;
        }

        $latDiff = $decoded['lat'] - $refLat;
        $lngDiff = $decoded['lng'] - $refLng;

        $adjustedLat = $decoded['lat'];
        $adjustedLng = $decoded['lng'];

        if ($latDiff > $resolution / 2.0) {
            $adjustedLat -= $resolution;
        } elseif ($latDiff < -$resolution / 2.0) {
            $adjustedLat += $resolution;
        }

        if ($lngDiff > $resolution / 2.0) {
            $adjustedLng -= $resolution;
        } elseif ($lngDiff < -$resolution / 2.0) {
            $adjustedLng += $resolution;
        }

        // Re-encode the adjusted center's prefix for the exact full code string
        $adjLatShifted = max(-90.0, min(89.999999, $adjustedLat)) + 90.0;
        $adjLngShifted = max(-180.0, min(179.999999, $adjustedLng)) + 180.0;
        $finalPrefix = '';
        $step = 20.0;
        for ($i = 0; $i < intdiv($paddingLength, 2); $i++) {
            $latDigit = (int) floor($adjLatShifted / $step);
            $lngDigit = (int) floor($adjLngShifted / $step);
            $adjLatShifted -= $latDigit * $step;
            $adjLngShifted -= $lngDigit * $step;
            $finalPrefix .= self::OLC_ALPHABET[$latDigit] . self::OLC_ALPHABET[$lngDigit];
            $step /= 20.0;
        }

        return $finalPrefix . strtoupper($shortCode);
    }
}
