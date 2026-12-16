<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\Position;
use App\Models\User;
use App\Support\Access;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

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
}
