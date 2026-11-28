<?php

namespace App\Http\Requests\Overtime;

use App\Support\Access;
use Illuminate\Foundation\Http\FormRequest;

class OvertimeRuleRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Access::admin() || Access::hr();
    }

    public function rules(): array
    {
        return [
            'branch_id' => 'nullable|integer|exists:branches,id|required_without:position_id',
            'position_id' => 'nullable|integer|exists:positions,id',
            'rate_per_hour' => 'required|integer|min:0|max:10000000',
            'threshold_minutes' => 'nullable|integer|min:0|max:480',
            'max_daily_minutes' => 'nullable|integer|min:0|max:1440',
        ];
    }

    public function messages(): array
    {
        return [
            'branch_id.required_without' => 'Pilih cabang, jabatan, atau keduanya.',
        ];
    }
}
