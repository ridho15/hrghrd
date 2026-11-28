<?php

namespace App\Http\Requests\Leave;

use App\Support\Access;
use Illuminate\Foundation\Http\FormRequest;

class LeaveReviseRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Access::admin() || Access::hr();
    }

    public function rules(): array
    {
        return [
            'approved_dates' => 'nullable|array',
            'approved_dates.*' => 'date_format:Y-m-d',
            'paid_dates' => 'nullable|array',
            'paid_dates.*' => 'date_format:Y-m-d',
            'revision_reason' => 'required|string|min:5|max:1000',
        ];
    }

    public function messages(): array
    {
        return ['revision_reason.required' => 'Alasan revisi wajib diisi.'];
    }
}
