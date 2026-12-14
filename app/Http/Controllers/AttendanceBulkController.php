<?php

namespace App\Http\Controllers;

use App\Http\Requests\Attendance\AttendanceBulkCorrectionRequest;
use App\Models\Branch;
use App\Services\AttendanceBulkCorrectionService;
use App\Support\Access;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Symfony\Component\HttpKernel\Exception\HttpException;

class AttendanceBulkController extends Controller
{
    public function index(Request $request, AttendanceBulkCorrectionService $service): View
    {
        abort_unless(Access::canReviewAttendance(), 403);
        $branches = (Access::admin() || Access::hr())
            ? Branch::orderBy('name')->get()
            : Branch::whereIn('id', Access::listBranchIds() ?? [(int) auth()->user()->branch_id])->get();
        $branchId = (int) $request->query('branch_id', $branches->first()?->id);
        abort_unless($branches->contains('id', $branchId), 403);
        $date = (string) $request->query('date', now('Asia/Jakarta')->subDay()->toDateString());
        abort_unless(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1, 422);

        $rows = $service->rows($branchId, $date);

        return view('attendance-bulk', compact('branches', 'branchId', 'date', 'rows'));
    }

    public function store(AttendanceBulkCorrectionRequest $request, AttendanceBulkCorrectionService $service): RedirectResponse
    {
        $data = $request->validated();
        try {
            $count = $service->apply((int) $data['branch_id'], $data['date'], array_map('intval', $data['shift_ids']), $data['mode'], $data['reason'], $request->user());
        } catch (HttpException $e) {
            if (! in_array($e->getStatusCode(), [409, 422], true)) {
                throw $e;
            }

            return back()->withErrors(['bulk' => $e->getMessage()])->withInput();
        }

        return back()->with('ok', "{$count} presensi dikoreksi.");
    }
}
