<?php

namespace App\Http\Controllers;

use App\Http\Requests\WarningLetter\WarningLetterFileRequest;
use App\Http\Requests\WarningLetter\WarningLetterStoreRequest;
use App\Models\Branch;
use App\Support\Access;
use App\Models\User;
use App\Models\WarningLetter;
use App\Services\WarningLetterService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class WarningLetterController extends Controller
{
    /**
     * Daftar SP (menu Hubungan Industrial), hanya Super Admin/HR.
     */
    public function index(Request $request): View
    {
        abort_unless(WarningLetterService::canManage(), 403);
        $branchId = (int) $request->query('branch_id', 0);
        $type = (string) $request->query('type', '');
        $status = (string) $request->query('status', '');

        $scope = Access::scopedBranchIds();
        $letters = WarningLetter::with(['employee.branch', 'employee.position'])
            ->when($scope !== null, fn ($q) => $q->whereHas('employee', fn ($e) => $e->whereIn('branch_id', $scope ?: [-1])))
            ->when($branchId > 0, fn ($q) => $q->whereHas('employee', fn ($e) => $e->where('branch_id', $branchId)))
            ->when(in_array($type, WarningLetter::TYPES, true), fn ($q) => $q->where('type', $type))
            ->when($status === 'active', fn ($q) => $q->active())
            ->when($status === 'expired', fn ($q) => $q->expired())
            ->orderByDesc('letter_date')->orderByDesc('id')
            ->paginate(25)->withQueryString();

        $branches = Access::scopedBranches();

        return view('warning-letters', compact('letters', 'branches', 'branchId', 'type', 'status'));
    }

    public function store(WarningLetterStoreRequest $request, int $userId, WarningLetterService $service): RedirectResponse
    {
        $employee = User::findOrFail($userId);
        abort_unless(WarningLetterService::canManageFor($employee->id), 403);
        $letter = $service->create($employee, $request->validated(), $request->file('file'), $request->user());

        return redirect()->route('people.show', $employee->id)->with('ok', "{$letter->type} {$letter->letter_number} diunggah.");
    }

    public function attachFile(WarningLetterFileRequest $request, int $id, WarningLetterService $service): RedirectResponse
    {
        $target = WarningLetter::findOrFail($id);
        abort_unless(WarningLetterService::canManageFor((int) $target->employee_id), 403);
        $letter = $service->attachPdf($target, $request->file('file'));

        return back()->with('ok', "PDF {$letter->letter_number} diunggah.");
    }

    public function destroy(Request $request, int $id, WarningLetterService $service): RedirectResponse
    {
        abort_unless(WarningLetterService::canManage(), 403);
        $data = $request->validate(['delete_reason' => 'required|string|min:5|max:500'], ['delete_reason.required' => 'Isi alasan penghapusan.']);
        $letter = WarningLetter::findOrFail($id);
        abort_unless(WarningLetterService::canManageFor((int) $letter->employee_id), 403);
        $service->delete($letter, $data['delete_reason']);

        return back()->with('ok', "SP {$letter->letter_number} dihapus dan tercatat di jejak audit.");
    }

    /**
     * Lihat (?inline=1) atau unduh PDF. Super Admin/HR, atau karyawan pemilik SP.
     */
    public function file(Request $request, int $id): StreamedResponse
    {
        $letter = WarningLetter::findOrFail($id);
        abort_unless(WarningLetterService::canView($letter), 403);
        abort_unless($letter->file_path && Storage::disk(WarningLetterService::DISK)->exists($letter->file_path), 404, 'Berkas PDF SP belum diunggah.');

        $name = preg_replace('/[^A-Za-z0-9._-]+/', '-', $letter->letter_number) . '.pdf';
        $disk = Storage::disk(WarningLetterService::DISK);

        return $request->boolean('inline')
            ? $disk->response($letter->file_path, $name, ['Content-Type' => 'application/pdf'])
            : $disk->download($letter->file_path, $name, ['Content-Type' => 'application/pdf']);
    }
}
