<?php

namespace App\Http\Requests\Kasbon;

use App\Services\CashAdvanceService;
use Illuminate\Foundation\Http\FormRequest;

class CashAdvanceStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return CashAdvanceService::canRecord();
    }

    public function rules(): array
    {
        return [
            'user_id' => 'required|integer|exists:users,id',
            'given_at' => 'required|date|before_or_equal:today',
            'amount' => 'required|integer|min:1000|max:100000000',
            'reason' => 'required|string|max:255',
        ];
    }

    public function attributes(): array
    {
        return ['user_id' => 'karyawan', 'given_at' => 'tanggal kasbon', 'amount' => 'jumlah', 'reason' => 'keperluan'];
    }
}
