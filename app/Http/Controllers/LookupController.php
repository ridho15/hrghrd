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

    /**
     * Pencarian alamat/lokasi peta melalui proxy server-side ke Nominatim OpenStreetMap
     * agar patuh CSP ('self'), membawa User-Agent resmi, dan menampilkan rekomendasi.
     */
    public function geocode(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return response()->json(['results' => []]);
        }

        $q = mb_substr($q, 0, 150);
        $cacheKey = 'hrg_geocode_' . sha1(mb_strtolower($q));

        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return response()->json(['results' => $cached]);
        }

        try {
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

                return response()->json([
                    'results' => [],
                    'message' => 'Layanan pencarian lokasi sedang sibuk. Silakan coba lagi atau geser pin langsung di peta.',
                ], 502);
            }

            $raw = $response->json();
            if (! is_array($raw)) {
                return response()->json(['results' => []]);
            }

            $results = collect($raw)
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

            if ($results !== []) {
                Cache::put($cacheKey, $results, now()->addMinutes(5));
            }

            return response()->json(['results' => $results]);
        } catch (Throwable $e) {
            Log::warning('Gagal menghubungi layanan geocoding.', ['error' => $e->getMessage()]);

            return response()->json([
                'results' => [],
                'message' => 'Layanan pencarian lokasi sedang tidak dapat dijangkau. Geser pin langsung di peta atau coba lagi sebentar lagi.',
            ], 502);
        }
    }
}
