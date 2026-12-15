<?php

namespace App\Http\Requests\Overtime;

use Illuminate\Foundation\Http\FormRequest;

class OvertimeStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check() && (bool) auth()->user()->active;
    }

    public function rules(): array
    {
        return [
            'user_id' => 'required|integer|exists:users,id',
            'branch_id' => 'nullable|integer|exists:branches,id',
            'date' => 'required|date_format:Y-m-d',
            'start_time' => 'required|date_format:H:i',
            'end_time' => 'required|date_format:H:i',
            'reason' => 'required|string|min:3|max:500',
            'approve_now' => 'nullable|boolean',
        ];
    }

    public function messages(): array
    {
        return [
            'reason.required' => 'Alasan lembur wajib diisi (contoh: backup cuti Fikri).',
            'start_time.date_format' => 'Jam mulai harus berformat JJ:MM.',
            'end_time.date_format' => 'Jam selesai harus berformat JJ:MM.',
        ];
    }
}
