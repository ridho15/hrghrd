<?php

namespace App\Http\Requests\Attendance;

use App\Support\Access;
use Illuminate\Foundation\Http\FormRequest;

class AttendanceBulkCorrectionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Access::canReviewAttendance();
    }

    public function rules(): array
    {
        return [
            'branch_id' => 'required|integer|exists:branches,id',
            'date' => 'required|date_format:Y-m-d',
            'mode' => 'required|in:present,absent',
            'reason' => 'required|string|min:5|max:500',
            'shift_ids' => 'required|array|min:1',
            'shift_ids.*' => 'integer',
        ];
    }

    public function messages(): array
    {
        return [
            'shift_ids.required' => 'Pilih minimal satu karyawan.',
            'reason.required' => 'Isi alasan koreksi (contoh: sistem error 26 Nov).',
        ];
    }
}
