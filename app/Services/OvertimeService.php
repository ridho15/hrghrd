<?php

namespace App\Services;

use App\Models\OvertimeEntry;
use App\Models\User;
use App\Support\Access;
use App\Support\Audit;
use App\Support\Period;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Lembur per hari: diinput karyawan (menunggu persetujuan) atau oleh admin/HR/
 * manajer cabang (boleh langsung disetujui), lalu disetujui atau ditolak.
 * Hanya lembur yang disetujui yang masuk payroll.
 */
class OvertimeService
{
    /**
     * @param  array{user_id: int, branch_id?: int|null, date: string, start_time: string, end_time: string, reason: string, approve_now?: bool}  $data
     */
    public function create(array $data, User $actor): OvertimeEntry
    {
        $employee = User::findOrFail($data['user_id']);
        $isSelf = $actor->id === $employee->id;
        $canManage = $this->canManage($employee);
        abort_unless($isSelf || $canManage, 403, 'Anda tidak berwenang mencatat lembur karyawan ini.');
        // Lokasi lembur (cabang backup) hanya boleh dipilih oleh atasan, karena
        // menentukan tarif; pengajuan karyawan sendiri selalu di cabang asalnya.
        $branchId = ($canManage && ! empty($data['branch_id'])) ? (int) $data['branch_id'] : $employee->branch_id;
        abort_unless($employee->isEmployedOn($data['date']), 422, 'Karyawan tidak aktif bekerja pada tanggal tersebut.');

        $start = Carbon::parse($data['date'] . ' ' . $data['start_time'], 'Asia/Jakarta');
        $end = Carbon::parse($data['date'] . ' ' . $data['end_time'], 'Asia/Jakarta');
        if ($end->lte($start)) {
            $end->addDay(); // lembur lewat tengah malam
        }
        $minutes = (int) $start->diffInMinutes($end);
        abort_if($minutes < 15, 422, 'Durasi lembur minimal 15 menit.');
        abort_if($minutes > 16 * 60, 422, 'Durasi lembur lebih dari 16 jam. Periksa jam mulai dan jam selesai.');
        abort_if($start->gt(now('Asia/Jakarta')->addDay()), 422, 'Lembur tidak bisa dicatat untuk tanggal yang akan datang.');

        if ($employee->branch_id) {
            Period::writable($employee->branch_id, $data['date']);
        }

        $overlap = OvertimeEntry::where('user_id', $employee->id)
            ->whereIn('status', ['pending', 'approved'])
            ->where('start_at', '<', $end)
            ->where('end_at', '>', $start)
            ->exists();
        abort_if($overlap, 409, 'Sudah ada lembur pada jam yang sama untuk karyawan ini.');

        $approveNow = ! empty($data['approve_now']) && ! $isSelf && $canManage;

        return DB::transaction(function () use ($employee, $branchId, $data, $start, $end, $minutes, $actor, $approveNow) {
            $entry = OvertimeEntry::create([
                'user_id' => $employee->id,
                'branch_id' => $branchId,
                'date' => $data['date'],
                'start_at' => $start,
                'end_at' => $end,
                'minutes' => $minutes,
                'reason' => trim($data['reason']),
                'status' => $approveNow ? 'approved' : 'pending',
                'created_by' => $actor->id,
                'decided_by' => $approveNow ? $actor->id : null,
                'decided_at' => $approveNow ? now('Asia/Jakarta') : null,
            ]);
            Audit::record('overtime_entry', $entry->id, $approveNow ? 'create_approved' : 'create', $entry->reason);

            return $entry;
        });
    }

    public function decide(OvertimeEntry $entry, bool $approve, ?string $note, User $actor): OvertimeEntry
    {
        $employee = $entry->user;
        abort_unless($this->canManage($employee), 403, 'Anda tidak berwenang memutuskan lembur ini.');
        abort_if($actor->id === $entry->user_id && ! Access::admin(), 403, 'Lembur sendiri harus disetujui atasan.');
        abort_unless($entry->status === 'pending', 409, 'Lembur ini sudah diputuskan.');
        abort_if(! $approve && trim((string) $note) === '', 422, 'Isi alasan penolakan.');
        if ($employee->branch_id) {
            Period::writable($employee->branch_id, $entry->date->toDateString());
        }

        $entry->update([
            'status' => $approve ? 'approved' : 'rejected',
            'decided_by' => $actor->id,
            'decided_at' => now('Asia/Jakarta'),
            'decision_note' => $note ? trim($note) : null,
        ]);
        Audit::record('overtime_entry', $entry->id, $approve ? 'approve' : 'reject', $note);

        return $entry;
    }

    public function delete(OvertimeEntry $entry, User $actor): void
    {
        $isOwnPending = $actor->id === $entry->user_id && $entry->status === 'pending';
        abort_unless($isOwnPending || $this->canManage($entry->user), 403);
        if ($entry->user->branch_id) {
            Period::writable($entry->user->branch_id, $entry->date->toDateString());
        }
        Audit::record('overtime_entry', $entry->id, 'delete', null, $entry->toArray());
        $entry->delete();
    }

    /**
     * Admin/HR, pemegang hak payroll, atau manajer cabang asal karyawan.
     */
    public function canManage(User $employee): bool
    {
        if (Access::brandAdmin()) {
            return Access::employee((int) $employee->id);
        }
        if (Access::admin() || Access::hr() || Access::canManagePayroll()) {
            return true;
        }

        return Access::manager() && $employee->branch_id && Access::branch((int) $employee->branch_id);
    }
}
