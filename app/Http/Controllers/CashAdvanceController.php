<?php

namespace App\Http\Controllers;

use App\Http\Requests\Kasbon\CashAdvanceCancelRequest;
use App\Http\Requests\Kasbon\CashAdvanceStoreRequest;
use App\Models\CashAdvance;
use App\Models\User;
use App\Services\CashAdvanceService;
use App\Support\Access;
use App\Support\PayrollPeriod;
use App\Support\Rules;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class CashAdvanceController extends Controller
{
    /**
     * Admin payroll melihat kasbon cabangnya; HR/Super Admin juga mencatat.
     * Karyawan lain hanya melihat kasbon miliknya sendiri.
     */
    public function index(Request $request): View
    {
        $user = $request->user();
        $manage = Access::canManagePayroll();
        $month = preg_match('/^\d{4}-\d{2}$/', (string) $request->query('month')) ? (string) $request->query('month') : PayrollPeriod::current();
        $branchId = (int) $request->query('branch_id', 0);
        if ($branchId > 0 && ! Access::branch($branchId)) {
            $branchId = 0;
        }
        $scope = Access::listBranchIds();

        $advances = CashAdvance::with(['user.branch', 'recorder', 'canceller'])
            ->where('month', $month)
            ->when(! $manage, fn ($q) => $q->where('user_id', $user->id))
            ->when($manage && $scope !== null, fn ($q) => $q->whereIn('branch_id', $scope ?: [-1]))
            ->when($manage && $branchId > 0, fn ($q) => $q->where('branch_id', $branchId))
            ->orderByDesc('given_at')->orderByDesc('id')
            ->get();

        $active = $advances->where('status', 'active');
        $perEmployee = $active->groupBy('user_id')->map(function ($rows) {
            $employee = $rows->first()->user;
            $limit = $employee ? CashAdvanceService::limitFor($employee) : null;
            $used = (int) $rows->sum('amount');

            return ['employee' => $employee, 'used' => $used, 'limit' => $limit, 'left' => $limit === null ? null : max(0, $limit - $used)];
        })->sortBy(fn ($r) => $r['employee']?->name)->values();

        $mine = null;
        if (! $manage) {
            $limit = CashAdvanceService::limitFor($user);
            $used = (int) $active->sum('amount');
            $mine = ['used' => $used, 'limit' => $limit, 'left' => $limit === null ? null : max(0, $limit - $used)];
        }

        $months = collect(range(0, 5))->map(fn ($i) => PayrollPeriod::monthFor(now('Asia/Jakarta')->subMonthsNoOverflow($i)))->unique()->values();
        if (! $months->contains($month)) {
            $months->prepend($month);
        }

        return view('kasbon', [
            'advances' => $advances,
            'perEmployee' => $perEmployee,
            'mine' => $mine,
            'manage' => $manage,
            'canRecord' => CashAdvanceService::canRecord(),
            'month' => $month,
            'months' => $months,
            'periodLabel' => PayrollPeriod::label($month),
            'branchId' => $branchId,
            'branches' => $manage ? Access::listBranches() : collect(),
            'total' => (int) $active->sum('amount'),
            'maxPct' => Rules::int('kasbon_max_pct'),
        ]);
    }

    public function store(CashAdvanceStoreRequest $request, CashAdvanceService $service): RedirectResponse
    {
        $data = $request->validated();
        $employee = User::findOrFail($data['user_id']);
        abort_unless(Access::employee($employee->id), 403);
        $advance = $service->record($employee, $data, $request->user());

        return redirect()->route('kasbon.index', ['month' => $advance->month, 'branch_id' => $request->input('branch_id')])
            ->with('ok', "Kasbon {$employee->name} Rp".number_format($advance->amount, 0, ',', '.').' dicatat dan akan dipotong di payroll '.PayrollPeriod::label($advance->month).'.');
    }

    public function cancel(CashAdvanceCancelRequest $request, int $id, CashAdvanceService $service): RedirectResponse
    {
        $advance = CashAdvance::findOrFail($id);
        abort_unless(Access::employee((int) $advance->user_id), 403);
        $service->cancel($advance, $request->validated()['cancel_reason'], $request->user());

        return back()->with('ok', 'Kasbon dibatalkan; tidak lagi dipotong dari gaji.');
    }
}
