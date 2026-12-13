<?php

namespace App\Http\Controllers;

use App\Http\Requests\Overtime\OvertimeDecisionRequest;
use App\Http\Requests\Overtime\OvertimeRuleRequest;
use App\Http\Requests\Overtime\OvertimeStoreRequest;
use App\Models\Branch;
use App\Models\OvertimeEntry;
use App\Models\OvertimeRule;
use App\Models\Position;
use App\Models\User;
use App\Services\OvertimeService;
use App\Support\Access;
use App\Support\Audit;
use App\Support\PayrollPeriod;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class OvertimeController extends Controller
{
    public function index(Request $request): View
    {
        $user = auth()->user();
        $isManager = Access::manager() || Access::canManagePayroll();
        $month = (string) $request->query('month', PayrollPeriod::current());
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1, 422);

        $branches = (! Access::brandAdmin() && (Access::admin() || Access::hr() || Access::canManagePayroll()))
            ? Branch::orderBy('name')->get()
            : Branch::whereIn('id', Access::listBranchIds() ?? [(int) $user->branch_id])->get();
        $branchId = $isManager ? (int) $request->query('branch_id', $branches->first()?->id) : (int) $user->branch_id;
        abort_if($isManager && $branchId && ! $branches->contains('id', $branchId), 403);
        $status = (string) $request->query('status', '');

        $range = PayrollPeriod::range($month, $branchId ?: null);
        $entries = OvertimeEntry::with(['user', 'branch', 'decider'])
            ->whereBetween('date', [$range['start']->toDateString(), $range['end']->toDateString()])
            ->when(! $isManager, fn ($q) => $q->where('user_id', $user->id))
            ->when($isManager && $branchId, fn ($q) => $q->where(fn ($w) => $w
                ->where('branch_id', $branchId)
                ->orWhereHas('user', fn ($u) => $u->where('branch_id', $branchId))))
            ->when(in_array($status, ['pending', 'approved', 'rejected'], true), fn ($q) => $q->where('status', $status))
            ->orderByDesc('date')->orderBy('start_at')
            ->get();

        $employees = $isManager
            ? User::whereIn('role', ['employee', 'manager'])->where('active', true)
                ->when(Access::brandAdmin(), fn ($q) => $q->whereIn('branch_id', Access::brandBranchIds() ?: [-1]))
                ->when(! Access::brandAdmin() && ! (Access::admin() || Access::hr() || Access::canManagePayroll()), fn ($q) => $q->where('branch_id', $user->branch_id))
                ->orderBy('name')->get(['id', 'name', 'branch_id'])
            : collect([$user]);

        $totals = [
            'approved_minutes' => (int) $entries->where('status', 'approved')->sum('minutes'),
            'pending' => $entries->where('status', 'pending')->count(),
        ];

        $rules = (Access::admin() || Access::hr()) ? OvertimeRule::with(['branch', 'position'])->orderBy('branch_id')->get() : collect();
        $positions = (Access::admin() || Access::hr()) ? Position::orderBy('name')->get() : collect();
        $periodLabel = PayrollPeriod::label($month, $branchId ?: null);

        return view('overtime', compact('entries', 'employees', 'branches', 'branchId', 'month', 'status', 'totals', 'isManager', 'rules', 'positions', 'periodLabel'));
    }

    public function store(OvertimeStoreRequest $request, OvertimeService $service): RedirectResponse
    {
        $entry = $this->attempt(fn () => $service->create($request->validated(), $request->user()));
        if ($entry instanceof RedirectResponse) {
            return $entry;
        }

        return back()->with('ok', $entry->status === 'approved'
            ? 'Lembur dicatat dan langsung disetujui.'
            : 'Lembur dicatat dan menunggu persetujuan.');
    }

    public function decide(OvertimeDecisionRequest $request, int $id, OvertimeService $service): RedirectResponse
    {
        $data = $request->validated();
        $result = $this->attempt(fn () => $service->decide(OvertimeEntry::findOrFail($id), $data['decision'] === 'approve', $data['note'] ?? null, $request->user()));
        if ($result instanceof RedirectResponse) {
            return $result;
        }

        return back()->with('ok', $data['decision'] === 'approve' ? 'Lembur disetujui.' : 'Lembur ditolak.');
    }

    public function decideMany(OvertimeDecisionRequest $request, OvertimeService $service): RedirectResponse
    {
        $data = $request->validated();
        abort_if(empty($data['ids']), 422, 'Pilih lembur yang akan diputuskan.');
        $done = 0;
        $result = $this->attempt(fn () => \Illuminate\Support\Facades\DB::transaction(function () use ($data, $service, $request, &$done) {
            // Semua atau tidak sama sekali: satu lembur yang tidak boleh diputuskan membatalkan semuanya.
            foreach (OvertimeEntry::whereIn('id', $data['ids'])->where('status', 'pending')->get() as $entry) {
                $service->decide($entry, $data['decision'] === 'approve', $data['note'] ?? null, $request->user());
                $done++;
            }
        }));
        if ($result instanceof RedirectResponse) {
            return $result;
        }

        return back()->with('ok', "{$done} lembur " . ($data['decision'] === 'approve' ? 'disetujui.' : 'ditolak.'));
    }

    public function destroy(int $id, OvertimeService $service): RedirectResponse
    {
        $service->delete(OvertimeEntry::findOrFail($id), auth()->user());

        return back()->with('ok', 'Lembur dihapus.');
    }

    /**
     * Jalankan aksi; penolakan aturan bisnis (409/422) kembali ke formulir dengan pesan.
     */
    private function attempt(callable $action): mixed
    {
        try {
            return $action();
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            if (! in_array($e->getStatusCode(), [403, 409, 422], true)) {
                throw $e;
            }

            return back()->withErrors(['overtime' => $e->getMessage() ?: 'Anda tidak berwenang atas salah satu lembur yang dipilih.'])->withInput();
        }
    }

    public function storeRule(OvertimeRuleRequest $request): RedirectResponse
    {
        $data = $request->validated();
        $rule = OvertimeRule::updateOrCreate(
            ['branch_id' => $data['branch_id'] ?? null, 'position_id' => $data['position_id'] ?? null],
            [
                'rate_per_hour' => $data['rate_per_hour'],
                'threshold_minutes' => $data['threshold_minutes'] ?? null,
                'max_daily_minutes' => $data['max_daily_minutes'] ?? null,
            ],
        );
        Audit::record('overtime_rule', $rule->id, 'save', null, null, $rule->toArray());

        return back()->with('ok', 'Aturan tarif lembur disimpan.');
    }

    public function destroyRule(int $id): RedirectResponse
    {
        abort_unless(Access::admin() || Access::hr(), 403);
        $rule = OvertimeRule::findOrFail($id);
        Audit::record('overtime_rule', $rule->id, 'delete', null, $rule->toArray());
        $rule->delete();

        return back()->with('ok', 'Aturan tarif lembur dihapus.');
    }
}
