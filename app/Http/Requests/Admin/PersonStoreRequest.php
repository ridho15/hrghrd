<?php

namespace App\Http\Requests\Admin;

use App\Support\Access;
use Illuminate\Foundation\Http\FormRequest;

class PersonStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Access::canManageEmployees();
    }

    protected function prepareForValidation(): void
    {
        if ($this->has('pc_tracking_override')) {
            $raw = $this->input('pc_tracking_override');
            if ($raw === '' || $raw === 'inherit' || $raw === null) {
                $this->merge(['pc_tracking_override' => null]);
            }
        }
    }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:120', 'regex:/^[^<>"`{}]+$/u'],
            'username' => 'nullable|string|max:60|unique:users,username',
            'email' => 'required|email|unique:users,email',
            'password' => 'required|string|min:8',
            'role' => 'required|in:' . implode(',', array_unique(array_merge(Access::assignableRoles(), $this->keptRoles()))),
            'brand_id' => 'nullable|required_if:role,brand_admin|exists:brands,id',
            'schedule_type' => 'nullable|in:shift,office_hours,flexible',
            'branch_id' => 'nullable|required_unless:role,admin,brand_admin|exists:branches,id',
            'allow_all_branches' => 'nullable|boolean',
            'pc_tracking_override' => 'nullable|boolean',
            'position_id' => 'nullable|exists:positions,id',
            'bank_name' => 'nullable|string|max:60',
            'bank_account_number' => 'nullable|string|max:60',
            'bank_account_name' => 'nullable|string|max:120',
            'hired_at' => 'required|date',
            'ended_at' => 'nullable|date|after_or_equal:hired_at',
            'base_salary' => 'required|integer|min:0',
        ];
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Nama lengkap wajib diisi.',
            'email.required' => 'Email wajib diisi.',
            'email.unique' => 'Email sudah terdaftar.',
            'password.required' => 'Kata sandi sementara wajib diisi.',
            'password.min' => 'Kata sandi minimal 8 karakter.',
            'role.required' => 'Peran pengguna wajib dipilih.',
            'role.in' => 'Peran tidak valid.',
            'branch_id.required_unless' => 'Cabang wajib dipilih untuk peran selain admin.',
            'branch_id.exists' => 'Cabang tidak ditemukan.',
            'hired_at.required' => 'Tanggal mulai bekerja wajib diisi.',
            'ended_at.after_or_equal' => 'Tanggal akhir kerja harus sama atau setelah tanggal mulai.',
            'base_salary.required' => 'Gaji bulanan wajib diisi.',
            'base_salary.min' => 'Gaji bulanan tidak boleh bernilai negatif.',
        ];
    }

    /**
     * @return array<int, string>
     */
    protected function keptRoles(): array
    {
        return [];
    }

    public function withValidator($validator): void
    {
        $validator->after(fn ($v) => $this->brandScopeErrors($v));
    }

    /**
     * Admin brand: cabang harus milik brand-nya dan tidak bisa mengubah akun di luar brand.
     */
    protected function brandScopeErrors($validator): void
    {
        if (! Access::brandAdmin()) {
            return;
        }
        $branchId = (int) $this->input('branch_id');
        if (! $branchId || ! Access::branch($branchId)) {
            $validator->errors()->add('branch_id', 'Pilih cabang milik brand Anda.');
        }
    }
}
