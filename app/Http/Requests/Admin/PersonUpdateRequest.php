<?php

namespace App\Http\Requests\Admin;

use App\Models\User;
use App\Support\Access;
use Illuminate\Foundation\Http\FormRequest;

class PersonUpdateRequest extends FormRequest
{
    public function authorize(): bool
    {
        if (! Access::canManageEmployees()) {
            return false;
        }
        $target = User::find((int) $this->route('id'));
        if (! $target) {
            return false;
        }

        return $target->id === (int) auth()->id() || Access::canTouchAccount($target);
    }

    protected function prepareForValidation(): void
    {
        $id = (int) $this->route('id');
        $currentUser = User::find($id);

        $merges = [];
        // Proteksi: akun sendiri tetap dengan perannya sekarang dan tetap aktif
        // (dulu dipaksa 'admin', yang akan menaikkan admin brand menjadi Super Admin).
        if ($id === (int) auth()->id()) {
            $merges['role'] = $currentUser?->role ?? 'employee';
            $merges['active'] = true;

            if ($currentUser?->role === 'brand_admin') {
                $merges['brand_id'] = $currentUser->brand_id;
            }
        } elseif (! $this->has('active')) {
            // Jika field active tidak dikirimkan, gunakan status akun saat ini
            $merges['active'] = $currentUser ? (bool) $currentUser->active : true;
        }

        // Gaji pokok hanya bisa diubah pengelola payroll, dan gaji sendiri hanya oleh Super Admin.
        // (Form lain seperti "reset perangkat" tidak bisa ikut menimpa gaji.)
        if ($currentUser && (! Access::canManagePayroll() || ($id === (int) auth()->id() && ! Access::admin()))) {
            $merges['base_salary'] = (int) $currentUser->base_salary;
        }

        if ($this->has('pc_tracking_override')) {
            $raw = $this->input('pc_tracking_override');
            if ($raw === '' || $raw === 'inherit' || $raw === null) {
                $merges['pc_tracking_override'] = null;
            }
        }

        if (! empty($merges)) {
            $this->merge($merges);
        }
    }

    public function rules(): array
    {
        $id = $this->route('id');

        return [
            'name' => ['required', 'string', 'max:120', 'regex:/^[^<>"`{}]+$/u'],
            'username' => 'nullable|string|max:60|unique:users,username,' . $id,
            'email' => 'required|email|unique:users,email,' . $id,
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
            'active' => 'required|boolean',
            'password' => 'nullable|string|min:8',
            'reset_device' => 'nullable|boolean',
            'is_test' => 'sometimes|boolean',
            'employment_status' => 'sometimes|in:active,permanent,candidate,training',
            'training_allowance' => 'nullable|integer|min:0|max:100000000',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $id = (int) $this->route('id');
            $this->brandScopeErrors($validator);
            if ($id === (int) auth()->id() && auth()->user()->role === 'admin' && ($this->input('role') !== 'admin' || !$this->boolean('active'))) {
                $validator->errors()->add('role', 'Akun admin sendiri tidak boleh dinonaktifkan atau diturunkan.');
            }
        });
    }

    public function messages(): array
    {
        return [
            'name.required' => 'Nama lengkap wajib diisi.',
            'email.required' => 'Email wajib diisi.',
            'email.unique' => 'Email sudah digunakan oleh akun lain.',
            'password.min' => 'Kata sandi minimal 8 karakter.',
            'branch_id.required_unless' => 'Cabang wajib dipilih untuk peran selain admin.',
            'ended_at.after_or_equal' => 'Tanggal akhir kerja harus sama atau setelah tanggal mulai.',
            'base_salary.min' => 'Gaji bulanan tidak boleh bernilai negatif.',
            'active.required' => 'Status keaktifan akun wajib ditentukan.',
            'active.boolean' => 'Status keaktifan akun harus bernilai aktif atau nonaktif.',
        ];
    }

    /**
     * Peran akun sendiri selalu boleh dipertahankan saat menyimpan profil sendiri.
     *
     * @return array<int, string>
     */
    protected function keptRoles(): array
    {
        return (int) $this->route('id') === (int) auth()->id() ? [(string) auth()->user()->role] : [];
    }

    /**
     * Admin brand: cabang harus milik brand-nya dan tidak bisa mengubah akun di luar brand.
     */
    protected function brandScopeErrors($validator): void
    {
        if (! Access::brandAdmin()) {
            return;
        }
        if ((int) $this->route('id') === (int) auth()->id()) {
            return; // profil sendiri: cabang boleh kosong
        }
        $branchId = (int) $this->input('branch_id');
        if (! $branchId || ! Access::branch($branchId)) {
            $validator->errors()->add('branch_id', 'Pilih cabang milik brand Anda.');
        }
    }
}
