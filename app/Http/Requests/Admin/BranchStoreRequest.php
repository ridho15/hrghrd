<?php

namespace App\Http\Requests\Admin;

use App\Support\Access;
use Illuminate\Foundation\Http\FormRequest;

class BranchStoreRequest extends FormRequest
{
    public function authorize(): bool
    {
        return Access::admin();
    }

    public function rules(): array
    {
        return [
            'code' => 'required|string|max:20|unique:branches,code',
            'name' => 'required|string|max:100',
            'latitude' => 'required|numeric|between:-90,90',
            'longitude' => 'required|numeric|between:-180,180',
            'radius_m' => 'required|integer|between:50,1000',
            'is_test' => 'sometimes|boolean',
            'late_penalty_enabled' => 'sometimes|boolean',
            'store_check_enabled' => 'sometimes|boolean',
            'store_check_blocks_checkout' => 'sometimes|boolean',
            'network_required' => 'sometimes|boolean',
            'network_ips' => 'nullable|string|max:2000',
            'checkin_selfie_required' => 'sometimes|boolean',
            'brand_id' => 'nullable|exists:brands,id',
        ];
    }

    public function messages(): array
    {
        return [
            'code.required' => 'Kode cabang wajib diisi.',
            'code.unique' => 'Kode cabang sudah digunakan.',
            'name.required' => 'Nama cabang wajib diisi.',
            'latitude.required' => 'Titik lintang (latitude) wajib diisi.',
            'latitude.between' => 'Titik lintang harus berada di antara -90 dan 90.',
            'longitude.required' => 'Titik bujur (longitude) wajib diisi.',
            'longitude.between' => 'Titik bujur harus berada di antara -180 dan 180.',
            'radius_m.required' => 'Radius area wajib diisi.',
            'radius_m.between' => 'Radius area harus antara 50 hingga 1.000 meter.',
        ];
    }

    public function withValidator($validator): void
    {
        $validator->after(function ($validator) {
            $entries = \App\Support\OfficeNetwork::parse($this->input('network_ips'));
            foreach ($entries as $entry) {
                if (! \App\Support\OfficeNetwork::isValidEntry($entry)) {
                    $validator->errors()->add('network_ips', "Alamat IP tidak valid: {$entry}");
                }
            }
            if ($this->boolean('network_required') && $entries === []) {
                $validator->errors()->add('network_ips', 'Isi minimal satu IP publik WiFi kantor sebelum mewajibkan WiFi kantor.');
            }
        });
    }
}
