<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Services\AttendanceRecapService;
use App\Support\Access;
use App\Support\PayrollPeriod;
use App\Support\XlsxWriter;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\View\View;

class AttendanceRecapController extends Controller
{
    /**
     * @return array{0: \Illuminate\Support\Collection<int, Branch>, 1: int, 2: string}
     */
    private function selection(Request $request): array
    {
        abort_unless(Access::canReviewAttendance() || Access::canManagePayroll(), 403);
        $branches = (! Access::brandAdmin() && (Access::admin() || Access::hr() || Access::canManagePayroll()))
            ? Branch::where('is_test', false)->orderBy('name')->get()
            : Branch::whereIn('id', Access::listBranchIds() ?? [(int) auth()->user()->branch_id])->get();
        $branchId = (int) $request->query('branch_id', $branches->first()?->id);
        abort_unless($branches->contains('id', $branchId), 403);
        $month = (string) $request->query('month', PayrollPeriod::current());
        abort_unless(preg_match('/^\d{4}-(0[1-9]|1[0-2])$/', $month) === 1, 422);

        return [$branches, $branchId, $month];
    }

    public function index(Request $request, AttendanceRecapService $service): View
    {
        [$branches, $branchId, $month] = $this->selection($request);
        $recap = $service->build($branchId, $month);
        $periodLabel = PayrollPeriod::label($month, $branchId);

        return view('attendance-recap', compact('branches', 'branchId', 'month', 'recap', 'periodLabel'));
    }

    public function export(Request $request, AttendanceRecapService $service): Response
    {
        [$branches, $branchId, $month] = $this->selection($request);
        $branch = $branches->firstWhere('id', $branchId);
        $bytes = XlsxWriter::build('Rekap ' . $month, $service->sheet($service->build($branchId, $month)));
        $name = 'rekap-presensi-' . preg_replace('/[^A-Za-z0-9]+/', '-', (string) $branch->code) . '-' . $month . '.xlsx';

        return response($bytes, 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="' . $name . '"',
        ]);
    }
}
