<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Brand;
use App\Models\User;
use App\Services\KpiService;
use App\Services\TimeTrackingKpiClient;
use App\Support\Access;
use App\Support\Audit;
use App\Support\PayrollPeriod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Collection;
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

        [$staff, $headOffice, $brands, $branches] = $this->resolveScope();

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

        $search = mb_substr(trim((string) $request->query('search', '')), 0, 80);
        $scoreBand = (string) $request->query('score_band', 'all');
        if (! in_array($scoreBand, ['all', 'good', 'fair', 'attention', 'unscored'], true)) {
            $scoreBand = 'all';
        }
        $trackerStatus = (string) $request->query('tracker_status', 'all');
        if (! in_array($trackerStatus, ['all', 'tracked', 'untracked', 'online', 'offline'], true)) {
            $trackerStatus = 'all';
        }
        $sort = (string) $request->query('sort', 'score_desc');
        if (! in_array($sort, ['score_desc', 'score_asc', 'active_desc', 'name_asc'], true)) {
            $sort = 'score_desc';
        }
        $forceRefresh = $staff && $request->boolean('refresh');

        $filters = [
            'search' => $staff ? $search : '',
            'score_band' => $staff ? $scoreBand : 'all',
            'tracker_status' => $staff ? $trackerStatus : 'all',
            'sort' => $staff ? $sort : 'score_desc',
        ];

        $result = $kpi->build($selected, $month, $staff ? null : (int) auth()->id(), $filters, $forceRefresh);
        $periodLabel = PayrollPeriod::label($month);

        $perPage = 10;
        $page = max(1, (int) $request->query('page', 1));
        $allRows = $result['rows'];
        $paginator = (new LengthAwarePaginator(
            array_slice($allRows, ($page - 1) * $perPage, $perPage),
            count($allRows),
            $perPage,
            $page,
            ['path' => $request->url()]
        ))->withQueryString();

        return view('kpi', compact(
            'month', 'brands', 'branches', 'brandId', 'branchId', 'staff', 'headOffice',
            'result', 'periodLabel', 'paginator', 'search', 'scoreBand', 'trackerStatus', 'sort'
        ) + [
            'weights' => KpiService::WEIGHTS,
        ]);
    }

    public function show(Request $request, int $userId, KpiService $kpi): View
    {
        $month = (string) $request->query('month', PayrollPeriod::current());
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1, 422);

        [$staff, $headOffice, $brands, $branches] = $this->resolveScope();

        if (! $staff) {
            abort_unless($userId === (int) auth()->id(), 403);
        }

        $person = User::with(['branch.brand', 'position'])->findOrFail($userId);
        abort_unless($person->branch && $branches->contains('id', (int) $person->branch_id), 403);

        $dateFilter = trim((string) $request->query('date', ''));
        if ($dateFilter !== '' && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dateFilter) !== 1) {
            $dateFilter = '';
        }
        $activityQuery = mb_substr(trim((string) $request->query('q', '')), 0, 80);

        $detail = $kpi->detail($person, $person->branch, $month, $dateFilter ?: null, $activityQuery ?: null);
        $periodLabel = PayrollPeriod::label($month, (int) $person->branch_id);

        $perPage = 10;
        $page = max(1, (int) $request->query('page', 1));
        $timelineItems = $detail['timeline'];
        $timelinePaginator = (new LengthAwarePaginator(
            array_slice($timelineItems, ($page - 1) * $perPage, $perPage),
            count($timelineItems),
            $perPage,
            $page,
            ['path' => $request->url()]
        ))->withQueryString();

        return view('kpi-show', [
            'person' => $person,
            'month' => $month,
            'periodLabel' => $periodLabel,
            'staff' => $staff,
            'headOffice' => $headOffice,
            'detail' => $detail,
            'timelinePaginator' => $timelinePaginator,
            'dateFilter' => $dateFilter,
            'activityQuery' => $activityQuery,
            'weights' => KpiService::WEIGHTS,
        ]);
    }

    public function categories(Request $request, TimeTrackingKpiClient $tracker): View
    {
        abort_unless(Access::admin() || Access::hr(), 403);

        $q = mb_substr(trim((string) $request->query('q', '')), 0, 80);
        $category = (string) $request->query('category', 'all');
        if (! in_array($category, ['all', 'productive', 'neutral', 'unproductive', 'uncategorized'], true)) {
            $category = 'all';
        }
        $page = max(1, (int) $request->query('page', 1));

        $resp = $tracker->categories($q, $category === 'all' ? '' : $category, $page, 20);
        $connected = $resp !== null;
        $rows = $resp['rows'] ?? [];
        $pagination = $resp['pagination'] ?? ['page' => 1, 'total_pages' => 1, 'total' => 0];

        return view('kpi-categories', compact('connected', 'rows', 'pagination', 'q', 'category'));
    }

    public function updateCategory(Request $request, TimeTrackingKpiClient $tracker): RedirectResponse
    {
        abort_unless(Access::admin() || Access::hr(), 403);

        $validated = $request->validate([
            'app_name' => ['required', 'string', 'max:128', 'regex:/^[^\x00-\x1F]+$/'],
            'category' => ['required', 'in:productive,neutral,unproductive'],
        ], [
            'app_name.required' => 'Nama aplikasi atau website wajib diisi.',
            'app_name.max' => 'Nama aplikasi atau website maksimal 128 karakter.',
            'category.in' => 'Pilih kategori antara Produktif, Netral, atau Non-produktif.',
        ]);

        $res = $tracker->updateCategory($validated['app_name'], $validated['category']);
        if (! $res['ok']) {
            return back()->withErrors(['category' => $res['error'] ?? 'Gagal memperbarui kategori.'])->withInput();
        }

        Audit::record('kpi_category', 0, 'update', null, null, ['app_name' => $validated['app_name'], 'category' => $validated['category']]);

        return back()->with('ok', "Kategori \"{$validated['app_name']}\" berhasil diperbarui dan disinkronkan ke Time Tracking.");
    }

    /**
     * @return array{0: bool, 1: bool, 2: Collection<int, Brand>, 3: Collection<int, Branch>}
     */
    private function resolveScope(): array
    {
        $staff = Access::canReviewAttendance() || Access::canManagePayroll() || Access::brandAdmin();
        $headOffice = ! Access::brandAdmin() && (Access::admin() || Access::hr());

        $brands = $headOffice ? Brand::orderBy('name')->get() : collect();
        $branches = $staff
            ? ($headOffice
                ? Branch::where('is_test', false)->with('brand')->orderBy('name')->get()
                : Branch::whereIn('id', Access::listBranchIds() ?: [-1])->with('brand')->orderBy('name')->get())
            : Branch::whereKey((int) auth()->user()->branch_id)->with('brand')->get();

        return [$staff, $headOffice, $brands, $branches];
    }
}
