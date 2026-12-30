<?php

namespace App\Http\Controllers;

use App\Services\EmployeeImport;
use App\Services\ShiftTransferService;
use App\Support\Access;
use App\Support\PayrollPeriod;
use App\Support\XlsxWriter;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Storage;
use Illuminate\View\View;

/**
 * Ekspor/impor jadwal shift untuk Super Admin, HR, Admin Brand, dan manajer cabang (sesuai cakupan cabang).
 */
class ShiftTransferController extends Controller
{
    public function export(Request $request, ShiftTransferService $service): Response
    {
        abort_unless(Access::manager(), 403);
        $range = PayrollPeriod::range(PayrollPeriod::current());
        $data = $request->validate([
            'branch_id' => 'nullable|integer',
            'date_from' => 'nullable|date',
            'date_to' => 'nullable|date|after_or_equal:date_from',
            'status' => 'nullable|in:draft,approved,cancelled',
            'format' => 'nullable|in:xlsx,csv',
        ]);
        $from = $data['date_from'] ?? $range['start']->toDateString();
        $to = $data['date_to'] ?? $range['end']->toDateString();
        abort_if(\Carbon\Carbon::parse($from)->diffInDays(\Carbon\Carbon::parse($to)) > 366, 422, 'Rentang ekspor maksimal 1 tahun.');
        $branchId = ! empty($data['branch_id']) ? (int) $data['branch_id'] : null;
        abort_if($branchId && ! Access::branch($branchId), 403);

        $rows = $service->exportRows($branchId, $from, $to, $data['status'] ?? null);
        $name = "jadwal-shift-{$from}-sd-{$to}";
        if (($data['format'] ?? 'xlsx') === 'csv') {
            return response(ShiftTransferService::csv($rows), 200, [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Content-Disposition' => "attachment; filename=\"{$name}.csv\"",
            ]);
        }

        return response(XlsxWriter::build('Jadwal Shift', $rows), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => "attachment; filename=\"{$name}.xlsx\"",
        ]);
    }

    public function template(): Response
    {
        abort_unless(Access::manager(), 403);
        $rows = [
            array_slice(ShiftTransferService::HEADERS, 0, 5),
            ['# Contoh, baris yang diawali # tidak diimpor', '', '', '', ''],
            ['# 2027-01-05', '08:00', '16:00', 'nama@perusahaan.co.id', 'KODECABANG'],
        ];

        return response(XlsxWriter::build('Jadwal Shift', $rows), 200, [
            'Content-Type' => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => 'attachment; filename="template-impor-jadwal-shift.xlsx"',
        ]);
    }

    public function form(): View
    {
        abort_unless(Access::manager(), 403);

        return view('shifts-import', ['branches' => Access::listBranches()]);
    }

    public function preview(Request $request, ShiftTransferService $service, EmployeeImport $reader): View|RedirectResponse
    {
        abort_unless(Access::manager(), 403);
        $request->validate(['file' => 'required|file|max:2048'], ['file.max' => 'Ukuran file maksimal 2 MB.']);
        $file = $request->file('file');
        $ext = strtolower($file->getClientOriginalExtension());
        if (! in_array($ext, ['csv', 'xlsx'], true)) {
            return back()->withErrors(['file' => 'Gunakan file .xlsx atau .csv.']);
        }
        $this->forgetUpload();
        $path = $file->store('imports', 'local');

        try {
            $rows = $reader->read(Storage::disk('local')->path($path), $ext);
            if (count($rows) < 2 || count($rows) > ShiftTransferService::MAX_ROWS + 1) {
                throw new \RuntimeException('File harus berisi 1–' . ShiftTransferService::MAX_ROWS . ' baris jadwal.');
            }
            $result = $service->check($rows);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);

            return back()->withErrors(['file' => $e instanceof \RuntimeException ? $e->getMessage() : 'File tidak dapat dibaca.']);
        }
        session(['shift_import' => ['path' => $path, 'ext' => $ext, 'user' => auth()->id()]]);

        return view('shifts-import', ['branches' => Access::listBranches(), 'result' => $result, 'fileName' => $file->getClientOriginalName()]);
    }

    public function commit(Request $request, ShiftTransferService $service, EmployeeImport $reader): RedirectResponse
    {
        abort_unless(Access::manager(), 403);
        $upload = session('shift_import');
        if (! $upload || (int) $upload['user'] !== (int) auth()->id() || ! Storage::disk('local')->exists($upload['path'])) {
            return redirect()->route('shifts.import')->withErrors(['file' => 'Sesi impor habis. Unggah file lagi.']);
        }
        $rows = $reader->read(Storage::disk('local')->path($upload['path']), $upload['ext']);
        $res = $service->commit($rows, $request->boolean('auto_approve') && Access::admin(), $request->user());
        $this->forgetUpload();

        $msg = "{$res['created']} jadwal shift berhasil diimpor.";
        if ($res['failed']) {
            $msg .= ' ' . count($res['failed']) . ' baris gagal saat disimpan: ' . implode(' ', array_slice($res['failed'], 0, 5));
        }

        return redirect()->route('shifts')->with('ok', $msg);
    }

    private function forgetUpload(): void
    {
        $old = session('shift_import');
        if ($old && ! empty($old['path'])) {
            Storage::disk('local')->delete($old['path']);
        }
        session()->forget('shift_import');
    }
}
