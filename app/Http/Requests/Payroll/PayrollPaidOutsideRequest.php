<?php

namespace App\Http\Requests\Payroll;

use App\Support\Access;
use Illuminate\Foundation\Http\FormRequest;

class PayrollPaidOutsideRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Access::canManagePayroll()
            && (! Access::brandAdmin() || Access::employee((int) $this->input('user_id')));
    }

    public function rules(): array
    {
        return [
            'user_id' => 'required|integer|exists:users,id',
            'month' => 'required|date_format:Y-m',
            'reason' => 'required_unless:undo,1|nullable|string|min:3|max:500',
            'amount_paid' => 'nullable|integer|min:0',
            'undo' => 'nullable|boolean',
        ];
    }

    public function messages(): array
    {
        return ['reason.required_unless' => 'Isi keterangan pembayaran (contoh: sudah ditransfer manual 25 Nov).'];
    }
}
