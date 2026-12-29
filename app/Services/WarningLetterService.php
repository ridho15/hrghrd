<?php

namespace App\Services;

use App\Models\User;
use App\Models\WarningLetter;
use App\Support\Access;
use App\Support\Audit;
use Carbon\Carbon;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Surat Peringatan: hanya Super Admin/HR yang mengunggah dan menghapus; setiap
 * unggah, lampiran PDF, dan hapus tercatat di Jejak Audit.
 */
class WarningLetterService
{
    public const DISK = 'local';

    /**
     * Super Admin/HR pusat, atau admin brand (untuk karyawan brand-nya; lihat canManageFor).
     */
    public static function canManage(): bool
    {
        return Access::admin() || Access::hr() || Access::brandAdmin();
    }

    public static function canManageFor(int $employeeId): bool
    {
        return Access::admin() || Access::hr() || (Access::brandAdmin() && Access::employee($employeeId));
    }

    public static function canView(WarningLetter $letter): bool
    {
        return self::canManageFor((int) $letter->employee_id)
            || ($letter->status === WarningLetter::STATUS_ISSUED && (int) $letter->employee_id === (int) auth()->id());
    }

    /**
     * @param  array{type: string, letter_number: string, letter_date: string, reason: string, valid_until?: string|null}  $data
     */
    public function create(User $employee, array $data, ?UploadedFile $pdf, ?User $actor): WarningLetter
    {
        $letterDate = Carbon::parse($data['letter_date'], 'Asia/Jakarta');
        $validUntil = ! empty($data['valid_until'])
            ? Carbon::parse($data['valid_until'], 'Asia/Jakarta')
            : $letterDate->copy()->addMonthsNoOverflow(WarningLetter::DEFAULT_VALID_MONTHS);

        $path = $pdf ? $pdf->store('warning-letters', self::DISK) : null;

        try {
            return DB::transaction(function () use ($employee, $data, $letterDate, $validUntil, $path, $pdf, $actor) {
                $letter = WarningLetter::create([
                    'employee_id' => $employee->id,
                    'type' => $data['type'],
                    'letter_number' => trim($data['letter_number']),
                    'letter_date' => $letterDate,
                    'reason' => trim($data['reason']),
                    'valid_until' => $validUntil,
                    'file_path' => $path,
                    'file_name' => $pdf ? basename($pdf->getClientOriginalName()) : null,
                    'created_by' => $actor?->id,
                ]);
                Audit::record('warning_letter', $letter->id, 'upload',
                    "{$letter->type} {$letter->letter_number} untuk {$employee->name}: {$letter->reason}", null, $this->snapshot($letter));

                return $letter;
            });
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk(self::DISK)->delete($path);
            }
            throw $e;
        }
    }

    public function attachPdf(WarningLetter $letter, UploadedFile $pdf): WarningLetter
    {
        $before = $this->snapshot($letter);
        $old = $letter->file_path;
        $letter->update([
            'file_path' => $pdf->store('warning-letters', self::DISK),
            'file_name' => basename($pdf->getClientOriginalName()),
        ]);
        if ($old) {
            Storage::disk(self::DISK)->delete($old);
        }
        Audit::record('warning_letter', $letter->id, 'attach_pdf', "PDF {$letter->letter_number} diunggah", $before, $this->snapshot($letter));

        return $letter;
    }

    public function delete(WarningLetter $letter, string $reason): void
    {
        $snapshot = $this->snapshot($letter);
        $path = $letter->file_path;
        DB::transaction(function () use ($letter, $reason, $snapshot) {
            Audit::record('warning_letter', $letter->id, 'delete', $reason, $snapshot);
            $letter->delete();
        });
        if ($path) {
            Storage::disk(self::DISK)->delete($path);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function snapshot(WarningLetter $letter): array
    {
        return [
            'employee_id' => $letter->employee_id,
            'type' => $letter->type,
            'letter_number' => $letter->letter_number,
            'letter_date' => $letter->letter_date?->toDateString(),
            'valid_until' => $letter->valid_until?->toDateString(),
            'reason' => $letter->reason,
            'file_name' => $letter->file_name,
        ];
    }
}
