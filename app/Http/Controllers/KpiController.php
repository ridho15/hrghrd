<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Brand;
use App\Services\KpiService;
use App\Support\Access;
use App\Support\PayrollPeriod;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * Halaman KPI gabungan (presensi HRIS + aktivitas komputer Time Tracking).
 * Super Admin/HR: semua brand; Admin Brand: cabang di brand-nya; manajer: cabang
 * sendiri; karyawan: KPI dirinya sendiri.
 */
class KpiController extends Controller
{
    public function index(Request $request, KpiService $kpi): View
    {
        $month = (string) $request->query('month', PayrollPeriod::current());
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1, 422);

        $staff = Access::canReviewAttendance() || Access::canManagePayroll() || Access::brandAdmin();
        $headOffice = ! Access::brandAdmin() && (Access::admin() || Access::hr());

        $brands = $headOffice ? Brand::orderBy('name')->get() : collect();
        $branches = $staff
            ? ($headOffice
                ? Branch::where('is_test', false)->with('brand')->orderBy('name')->get()
                : Branch::whereIn('id', Access::listBranchIds() ?: [-1])->with('brand')->orderBy('name')->get())
            : Branch::whereKey((int) auth()->user()->branch_id)->with('brand')->get();

        $brandId = $headOffice ? (int) $request->query('brand_id', 0) : 0;
        if ($brandId) {
            abort_unless($brands->contains('id', $brandId), 404);
        }
        $branchId = $staff ? (int) $request->query('branch_id', 0) : 0;
        if ($branchId) {
            abort_unless($branches->contains('id', $branchId), 403);
        }

        $selected = $branches
            ->when($brandId, fn ($c) => $c->where('brand_id', $brandId))
            ->when($branchId, fn ($c) => $c->where('id', $branchId))
            ->values();

        $result = $kpi->build($selected, $month, $staff ? null : (int) auth()->id());
        $periodLabel = PayrollPeriod::label($month);

        return view('kpi', compact('month', 'brands', 'branches', 'brandId', 'branchId', 'staff', 'headOffice', 'result', 'periodLabel') + [
            'weights' => KpiService::WEIGHTS,
        ]);
    }
}
