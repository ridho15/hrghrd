<?php

namespace App\Http\Requests\Kasbon;

use App\Services\CashAdvanceService;
use Illuminate\Foundation\Http\FormRequest;

class CashAdvanceCancelRequest extends FormRequest
{
    public function authorize(): bool
    {
        return CashAdvanceService::canRecord();
    }

    public function rules(): array
    {
        return ['cancel_reason' => 'required|string|max:255'];
    }

    public function attributes(): array
    {
        return ['cancel_reason' => 'alasan pembatalan'];
    }
}
