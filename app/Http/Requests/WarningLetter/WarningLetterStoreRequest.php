<?php

namespace App\Http\Requests\WarningLetter;

use App\Models\WarningLetter;
use App\Services\WarningLetterService;
use Illuminate\Foundation\Http\FormRequest;

class WarningLetterStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return WarningLetterService::canManage();
    }

    public function rules(): array
    {
        return [
            'type' => 'required|in:' . implode(',', WarningLetter::TYPES),
            'letter_number' => 'required|string|max:100|unique:warning_letters,letter_number',
            'letter_date' => 'required|date_format:Y-m-d',
            'valid_until' => 'nullable|date_format:Y-m-d|after_or_equal:letter_date',
            'reason' => 'required|string|min:10|max:2000',
            'file' => 'required|file|mimes:pdf|max:5120',
        ];
    }

    public function messages(): array
    {
        return [
            'letter_number.unique' => 'Nomor surat sudah dipakai SP lain.',
            'file.required' => 'Lampirkan berkas PDF surat peringatan.',
            'file.mimes' => 'Berkas harus PDF.',
            'file.max' => 'Ukuran PDF maksimal 5 MB.',
            'reason.min' => 'Alasan minimal 10 karakter.',
            'valid_until.after_or_equal' => 'Tanggal berlaku sampai tidak boleh sebelum tanggal surat.',
        ];
    }
}
