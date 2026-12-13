<?php

namespace App\Http\Controllers;

use App\Http\Requests\Leave\LeaveReviseRequest;
use App\Http\Requests\Leave\LeaveReviewRequest;
use App\Http\Requests\Leave\LeaveStoreRequest;
use App\Models\LeaveRequest;
use App\Models\Shift;
use App\Models\User;
use App\Services\LeaveService;
use App\Support\Access;
use App\Support\Audit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class LeaveController extends Controller
{
    public function index(Request $request)
    {
        $user = auth()->user();
        $query = LeaveRequest::with(['user.branch', 'user.position', 'days'])
            ->where(fn ($q) => Access::manager()
                ? $q->when(! Access::admin(), fn ($x) => $x->whereHas('user', fn ($u) => $u->whereIn('branch_id', Access::listBranchIds() ?: [-1])))
                : $q->where('user_id', $user->id)
            )
            ->when($request->query('search'), function ($q, $search) {
                $search = trim((string) $search);
                if ($search === '') {
                    return;
                }
                $searchUsername = ltrim($search, '@');
                $q->where(function ($sub) use ($search, $searchUsername) {
                    $sub->whereHas('user', fn ($u) => $u->where('name', 'like', "%{$search}%")
                            ->orWhere('email', 'like', "%{$search}%")
                            ->orWhere('username', 'like', "%{$searchUsername}%")
                        )
                        ->orWhere('reason', 'like', "%{$search}%");
                });
            })
            ->when($request->query('type'), fn ($q, $t) => $q->where('type', $t))
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->latest('id');

        $requests = $query->paginate(10)->withQueryString();

        $people = Access::manager()
            ? User::active()
                ->when(! Access::admin(), fn ($q) => $q->whereIn('branch_id', Access::listBranchIds() ?: [-1]))
                ->orderBy('name')
                ->get()
            : collect();

        $days = $requests->mapWithKeys(fn ($r) => [$r->id => $r->days->sortBy('date')]);

        return view('leave', compact('requests', 'people', 'days'));
    }

    public function create()
    {
        $user = auth()->user();
        $people = Access::manager()
            ? User::active()
                ->when(! Access::admin(), fn ($q) => $q->whereIn('branch_id', Access::listBranchIds() ?: [-1]))
                ->orderBy('name')
                ->get()
            : collect();

        $activeLeaves = LeaveRequest::whereIn('status', ['approved', 'pending'])
            ->whereIn('type', ['leave', 'leave_exchange'])
            ->when(! Access::admin(), fn ($q) => Access::manager()
                ? $q->whereHas('user', fn ($u) => $u->whereIn('branch_id', Access::listBranchIds() ?: [-1]))
                : $q->where('user_id', $user->id)
            )
            ->with(['user', 'days'])
            ->latest('start_date')
            ->get();

        return view('leave-create', compact('people', 'activeLeaves'));
    }

    public function show(int $id)
    {
        $leave = LeaveRequest::with(['user.branch', 'user.position', 'days', 'originalLeave.days'])->findOrFail($id);
        $user = auth()->user();

        if (! Access::admin()) {
            if (Access::manager()) {
                abort_unless($leave->user && Access::employee((int) $leave->user_id), 403);
            } else {
                abort_unless($leave->user_id === $user->id, 403);
            }
        }

        $affectedShifts = Shift::with(['branch', 'attendance', 'exceptions'])
            ->where('user_id', $leave->user_id)
            ->whereDate('start_at', '>=', $leave->start_date)
            ->whereDate('start_at', '<=', $leave->end_date)
            ->orderBy('start_at')
            ->get();

        $branchPeers = User::active()
            ->with(['branch', 'position'])
            ->when(! Access::admin() && $leave->user?->branch_id, fn ($q, $bid) => $q->where('branch_id', $bid))
            ->when(! Access::admin() && ! $leave->user?->branch_id, fn ($q) => $q->where('branch_id', $user->branch_id))
            ->where('id', '!=', $leave->user_id)
            ->whereIn('role', ['employee', 'manager'])
            ->orderByRaw('CASE WHEN branch_id = ? THEN 0 ELSE 1 END', [(int) ($leave->user?->branch_id ?? 0)])
            ->orderBy('name')
            ->get();

        $balance = app(LeaveService::class)->balance($leave);

        return view('leave-show', compact('leave', 'affectedShifts', 'branchPeers', 'balance'));
    }

    public function store(LeaveStoreRequest $request, LeaveService $service)
    {
        $leave = $service->submit($request->user(), $request->validated(), $request->file('certificate'));

        return redirect()->route('leave.show', $leave->id)->with('ok', 'Pengajuan izin berhasil dikirim.');
    }

    public function review(LeaveReviewRequest $request, int $id, LeaveService $service)
    {
        $data = $request->validated();
        $leave = LeaveRequest::findOrFail($id);
        $service->review(
            $leave,
            auth()->user(),
            $data['approved_dates'] ?? [],
            $data['paid_dates'] ?? [],
            $data['review_note'],
            $data['replacements'] ?? [],
            (bool) ($data['vacate_shifts'] ?? false)
        );

        return redirect()->route('leave.show', $leave->id)->with('ok', 'Keputusan pengajuan berhasil disimpan per tanggal.');
    }

    public function revise(LeaveReviseRequest $request, int $id, LeaveService $service)
    {
        $data = $request->validated();
        $leave = LeaveRequest::findOrFail($id);
        $service->revise($leave, $request->user(), $data['approved_dates'] ?? [], $data['paid_dates'] ?? [], $data['revision_reason']);

        return redirect()->route('leave.show', $leave->id)->with('ok', 'Keputusan direvisi dan tercatat di jejak audit.');
    }

    public function certificate(int $id)
    {
        $leave = LeaveRequest::findOrFail($id);
        abort_unless($leave->certificate_path, 404, 'Data pengajuan ini tidak memiliki lampiran surat.');
        abort_unless(Access::employee($leave->user_id), 403, 'Anda tidak memiliki hak akses untuk dokumen ini.');
        abort_unless(
            Storage::disk('local')->exists($leave->certificate_path),
            404,
            'Berkas surat dokter tidak ditemukan di server penyimpanan.'
        );

        if (request()->query('inline') || request()->query('preview')) {
            return Storage::disk('local')->response($leave->certificate_path, $leave->certificate_name ?: 'surat-sakit');
        }

        return Storage::disk('local')->download($leave->certificate_path, $leave->certificate_name ?: 'surat-sakit');
    }

    public function destroy(int $id)
    {
        $leave = LeaveRequest::with('user')->findOrFail($id);
        $user = auth()->user();

        // Karyawan hanya bisa membatalkan miliknya; Manager cabangnya; Admin semua
        if (! Access::admin()) {
            if (Access::manager()) {
                abort_unless($leave->user && Access::employee((int) $leave->user_id), 403);
            } else {
                abort_unless($leave->user_id === $user->id, 403);
            }
        }

        if ($leave->status !== 'pending') {
            if (! Access::manager()) {
                return back()->withErrors(['leave' => 'Pengajuan yang sudah diputuskan hanya dapat dibatalkan oleh Manajer atau Super Admin.']);
            }
            foreach ($leave->days as $d) {
                \App\Support\Period::writable($leave->user->branch_id, (string) $d->date);
            }
        }

        if ($leave->certificate_path && Storage::disk('local')->exists($leave->certificate_path)) {
            Storage::disk('local')->delete($leave->certificate_path);
        }

        $leave->days()->delete();
        $leave->delete();
        Audit::record('leave', $id, 'cancel', 'Pengajuan izin/sakit dibatalkan.');

        return redirect()->route('leave')->with('ok', 'Pengajuan izin berhasil dibatalkan.');
    }
}

