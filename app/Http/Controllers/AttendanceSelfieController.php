<?php

namespace App\Http\Controllers;

use App\Models\AttendanceSelfie;
use App\Models\Branch;
use App\Services\SelfieGuard;
use App\Support\Access;
use App\Support\Audit;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Tinjau selfie check-in: yang mencurigakan diperiksa admin/HR/manajer cabang.
 */
class AttendanceSelfieController extends Controller
{
    private function branches()
    {
        return (Access::admin() || Access::hr())
            ? Branch::orderBy('name')->get(['id', 'name'])
            : Branch::whereIn('id', Access::listBranchIds() ?? [(int) auth()->user()->branch_id])->get(['id', 'name']);
    }

    public function index(Request $request): View
    {
        abort_unless(Access::canReviewAttendance(), 403);
        $branches = $this->branches();
        $branchId = (int) $request->query('branch_id', 0);
        abort_if($branchId && ! $branches->contains('id', $branchId), 403);
        $status = (string) $request->query('status', 'suspect');
        $date = (string) $request->query('date', '');

        $selfies = AttendanceSelfie::with(['user', 'branch', 'attendance', 'reviewer'])
            ->whereIn('branch_id', $branchId ? [$branchId] : $branches->pluck('id')->all())
            ->when(in_array($status, ['suspect', 'ok', 'reviewed_ok', 'reviewed_rejected'], true), fn ($q) => $q->where('status', $status))
            ->when(preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) === 1, fn ($q) => $q->whereDate('created_at', $date))
            ->latest('id')->paginate(30)->withQueryString();

        return view('attendance-selfies', compact('selfies', 'branches', 'branchId', 'status', 'date'));
    }

    public function image(int $id): StreamedResponse
    {
        $selfie = AttendanceSelfie::findOrFail($id);
        abort_unless(
            (Access::canReviewAttendance() && $selfie->branch_id && Access::branch((int) $selfie->branch_id)) || (int) $selfie->user_id === (int) auth()->id(),
            403
        );
        abort_unless(Storage::disk(SelfieGuard::DISK)->exists($selfie->path), 404);

        return Storage::disk(SelfieGuard::DISK)->response($selfie->path, null, ['Cache-Control' => 'private, max-age=300']);
    }

    public function review(Request $request, int $id): RedirectResponse
    {
        $selfie = AttendanceSelfie::with('attendance')->findOrFail($id);
        abort_unless(Access::canReviewAttendance() && $selfie->branch_id && Access::branch((int) $selfie->branch_id), 403);
        abort_if((int) $selfie->user_id === (int) auth()->id() && ! Access::admin(), 403, 'Tidak boleh meninjau selfie sendiri.');
        $data = $request->validate(['decision' => 'required|in:ok,reject', 'note' => 'required_if:decision,reject|nullable|string|max:500'],
            ['note.required_if' => 'Isi alasan penolakan.']);

        $selfie->update([
            'status' => $data['decision'] === 'ok' ? 'reviewed_ok' : 'reviewed_rejected',
            'reviewed_by' => auth()->id(),
            'reviewed_at' => now(),
        ]);
        Audit::record('attendance_selfie', $selfie->id, $data['decision'] === 'ok' ? 'review_ok' : 'review_reject', $data['note'] ?? null);

        if ($data['decision'] === 'reject' && $selfie->attendance) {
            return redirect()->route('attendance.bulk', [
                'branch_id' => $selfie->branch_id,
                'date' => $selfie->attendance->checkin_at?->toDateString(),
            ])->with('ok', 'Selfie ditolak. Bila presensinya perlu dijadikan Alfa, pilih karyawan tersebut di bawah lalu "Jadikan Alfa".');
        }

        return back()->with('ok', 'Selfie ditandai wajar.');
    }
}
