<?php

namespace App\Http\Controllers;

use App\Support\Access;
use App\Support\AdminNotifier;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

class AdminNotificationController extends Controller
{
    public function index(): View
    {
        abort_unless(Access::manager() || Access::canReviewAttendance(), 403);
        $notifications = AdminNotifier::visibleQuery()->orderByRaw('read_at is not null')->orderByDesc('id')->limit(200)->get();

        return view('notifications', compact('notifications'));
    }

    public function read(int $id): RedirectResponse
    {
        abort_unless(Access::manager() || Access::canReviewAttendance(), 403);
        AdminNotifier::visibleQuery()->where('id', $id)->whereNull('read_at')->update(['read_at' => now(), 'read_by' => auth()->id()]);

        return back();
    }

    public function readAll(): RedirectResponse
    {
        abort_unless(Access::manager() || Access::canReviewAttendance(), 403);
        AdminNotifier::visibleQuery()->whereNull('read_at')->update(['read_at' => now(), 'read_by' => auth()->id()]);

        return back()->with('ok', 'Semua notifikasi ditandai sudah dibaca.');
    }
}
