<?php

namespace App\Http\Requests\WarningLetter;

use App\Services\WarningLetterService;
use Illuminate\Foundation\Http\FormRequest;

class WarningLetterFileRequest extends FormRequest
{
    public function authorize(): bool
    {
        return WarningLetterService::canManage();
    }

    public function rules(): array
    {
        return ['file' => 'required|file|mimes:pdf|max:5120'];
    }

    public function messages(): array
    {
        return ['file.mimes' => 'Berkas harus PDF.', 'file.max' => 'Ukuran PDF maksimal 5 MB.'];
    }
}
