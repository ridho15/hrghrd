<?php

namespace App\Http\Requests\Overtime;

use Illuminate\Foundation\Http\FormRequest;

class OvertimeDecisionRequest extends FormRequest
{
    public function authorize(): bool
    {
        return auth()->check() && (bool) auth()->user()->active;
    }

    public function rules(): array
    {
        return [
            'decision' => 'required|in:approve,reject',
            'note' => 'nullable|string|max:500',
            'ids' => 'nullable|array',
            'ids.*' => 'integer',
        ];
    }
}
