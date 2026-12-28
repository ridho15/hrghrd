<?php

namespace App\Http\Controllers;

use App\Models\Branch;
use App\Models\Shift;
use App\Models\StoreCheck;
use App\Services\StoreCheck\StoreCheckService;
use App\Support\Access;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;

class StoreCheckController extends Controller
{
    public function __construct(private StoreCheckService $service) {}

    /** Halaman karyawan: tugas buka/tutup hari ini + anomali yang menunggu bukti. */
    public function index(Request $request)
    {
        $user = $request->user();
        $today = now('Asia/Jakarta')->toDateString();
        $duty = $this->service->dutyFor($user, $today);

        $checks = [];
        foreach ($duty as $type => $shift) {
            $checks[$type] = $shift ? $this->service->find((int) $shift->branch_id, $today, $type) : null;
        }

        // Anomali 3 hari terakhir di cabang tempat pengguna bertugas, yang masih butuh bukti.
        $branchIds = Shift::where('user_id', $user->id)->where('start_at', '>=', now()->subDays(3)->startOfDay())->pluck('branch_id')->unique()->all();
        $pendingProof = StoreCheck::with('branch')->whereIn('branch_id', $branchIds ?: [-1])
            ->whereIn('anomaly_status', ['open', 'escalated'])
            ->whereDate('business_date', '>=', now()->subDays(3)->toDateString())
            ->orderByDesc('business_date')->get()
            ->filter(fn (StoreCheck $c) => in_array((int) $user->id, $this->service->dutyUserIds($c), true))
            ->values();

        return view('store-checks', compact('duty', 'checks', 'pendingProof'));
    }

    public function store(Request $request, string $type): RedirectResponse
    {
        abort_unless(in_array($type, ['open', 'close'], true), 404);
        $data = $request->validate([
            'shift_id' => 'required|integer',
            'photo_lock' => 'required|string|max:9000000',
            'photo_process' => 'required|string|max:9000000',
            'video' => 'required|file|max:40960',
        ], [
            'photo_lock.required' => 'Jepret foto gembok dulu.',
            'photo_process.required' => 'Jepret foto saat proses dulu.',
            'video.required' => 'Rekam video prosesnya dulu.',
            'video.max' => 'Video terlalu besar. Rekam maksimal 20 detik.',
        ]);
        $shift = Shift::with('branch')->where('id', $data['shift_id'])->where('user_id', $request->user()->id)->firstOrFail();
        $check = $this->service->submit($request->user(), $shift, $type, $data['photo_lock'], $data['photo_process'], $request->file('video'));

        return redirect()->route('store-checks.index')->with('ok', "Laporan {$check->typeLabel()} terkirim. AI sedang memeriksa; hasilnya muncul di halaman ini.");
    }

    public function proof(Request $request, int $id): RedirectResponse
    {
        $check = StoreCheck::with('branch')->findOrFail($id);
        $user = $request->user();
        abort_unless(in_array((int) $user->id, $this->service->dutyUserIds($check), true) || (Access::canReviewAttendance() && Access::branch((int) $check->branch_id)), 403);
        $data = $request->validate(['photo' => 'required|string|max:9000000'], ['photo.required' => 'Jepret foto bukti dulu.']);
        $check = $this->service->submitProof($check, $data['photo'], 'hris', $user->name);

        return back()->with('ok', $check->anomaly_status === 'resolved'
            ? 'Foto bukti diterima dan anomali selesai.'
            : 'Foto bukti terkirim. Admin akan mengecek.');
    }

    /** Rekap untuk admin/manajer. */
    public function admin(Request $request)
    {
        abort_unless(Access::canReviewAttendance() || Access::manager(), 403);
        $allowed = Access::listBranchIds();
        $from = $request->query('date', now('Asia/Jakarta')->subDays(6)->toDateString());
        $to = $request->query('to', $request->query('date') ?: now('Asia/Jakarta')->toDateString());
        $branchId = $request->query('branch_id') ? (int) $request->query('branch_id') : null;
        $status = (string) $request->query('status', '');

        $checks = StoreCheck::with(['branch', 'user', 'resolver'])
            ->whereDate('business_date', '>=', $from)->whereDate('business_date', '<=', $to)
            ->when($allowed !== null, fn ($q) => $q->whereIn('branch_id', $allowed ?: [-1]))
            ->when($branchId, fn ($q) => $q->where('branch_id', $branchId))
            ->when($status === 'anomaly', fn ($q) => $q->where('anomaly_status', '!=', 'none'))
            ->when($status === 'open', fn ($q) => $q->whereIn('anomaly_status', ['open', 'proof_submitted', 'escalated']))
            ->orderByDesc('business_date')->orderBy('branch_id')->orderBy('type')
            ->paginate(30)->withQueryString();

        $branches = Branch::where('active', true)->where('store_check_enabled', true)
            ->when($allowed !== null, fn ($q) => $q->whereIn('id', $allowed ?: [-1]))->orderBy('name')->get();

        return view('store-checks-admin', compact('checks', 'branches', 'from', 'to', 'branchId', 'status'));
    }

    public function resolve(Request $request, int $id): RedirectResponse
    {
        $check = StoreCheck::findOrFail($id);
        abort_unless(Access::canReviewAttendance() && Access::branch((int) $check->branch_id), 403);
        $data = $request->validate(['note' => 'required|string|max:500'], ['note.required' => 'Isi catatan penyelesaian.']);
        abort_if($check->anomaly_status === 'none' || $check->anomaly_status === 'resolved', 422, 'Tidak ada anomali yang perlu diselesaikan.');
        $this->service->resolve($check, $request->user(), $data['note']);

        return back()->with('ok', 'Anomali ditandai selesai.');
    }

    /** Foto/video untuk pengguna yang login (pemilik laporan, yang bertugas, atau peninjau cabang). */
    public function media(Request $request, int $id, string $kind): StreamedResponse
    {
        $check = StoreCheck::findOrFail($id);
        $user = $request->user();
        abort_unless(
            (int) $check->user_id === (int) $user->id
            || in_array((int) $user->id, $this->service->dutyUserIds($check), true)
            || ((Access::canReviewAttendance() || Access::manager()) && Access::branch((int) $check->branch_id)),
            403
        );

        return $this->stream($check, $kind);
    }

    /** Foto/video lewat tautan bertanda tangan (dikirim ke Lorium, berlaku 7 hari). */
    public function signedMedia(Request $request, int $id, string $kind): StreamedResponse
    {
        abort_unless($request->hasValidSignature(), 403);

        return $this->stream(StoreCheck::findOrFail($id), $kind);
    }

    private function stream(StoreCheck $check, string $kind): StreamedResponse
    {
        $path = match ($kind) {
            'lock' => $check->photo_lock_path,
            'process' => $check->photo_process_path,
            'video' => $check->video_deleted_at ? null : $check->video_path,
            'proof' => $check->proof_path,
            default => null,
        };
        abort_unless($path && Storage::disk(StoreCheckService::DISK)->exists($path), 404);

        return Storage::disk(StoreCheckService::DISK)->response($path, null, ['Cache-Control' => 'private, max-age=300']);
    }
}
