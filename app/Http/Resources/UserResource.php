<?php

namespace App\Http\Resources;

use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Hash;

/**
 * @mixin \App\Models\User
 */
class UserResource extends JsonResource
{
    public function toArray($request): array
    {
        // Data pribadi/gaji hanya untuk pemilik akun atau pengelola payroll/HR.
        $viewer = $request->user();
        $self = $viewer && (int) $viewer->id === (int) $this->id;
        $privileged = $self || \App\Support\Access::canManagePayroll();

        return [
            'id'                   => $this->id,
            'name'                 => $this->name,
            'username'             => $this->username,
            'email'                => $this->email,
            'role'                 => $this->role,
            'schedule_type'        => $this->schedule_type ?? 'shift',
            'active'               => $this->active,
            'must_change_password' => (bool) $this->must_change_password,
            'hired_at'             => $this->hired_at?->toDateString(),
            'base_salary'          => $this->when($privileged, $this->base_salary),
            'branch'               => $this->whenLoaded('branch', fn () => [
                'id'   => $this->branch->id,
                'name' => $this->branch->name,
                'code' => $this->branch->code,
            ]),
            'position'             => $this->whenLoaded('position', fn () => [
                'id'   => $this->position->id,
                'name' => $this->position->name,
            ]),
            'manager'              => $this->manager ? [
                'id'       => $this->manager->id,
                'name'     => $this->manager->name,
                'email'    => $this->manager->email,
                'position' => $this->manager->position?->name ?? 'Manager Cabang',
            ] : null,
            'unit'                 => $this->unit ?? 'Operasional',
            'employment_status'    => $this->employment_status ?? 'active',
            'entity_name'          => $this->entity_name ?? 'PT HR Group Indonesia',
            'nik_masked'           => $this->getMaskedNik(),
            'phone'                => $this->when($privileged || \App\Support\Access::manager(), $this->phone),
            'address'              => $this->when($privileged, $this->address),
            'identity_verification' => [
                'ktp_submitted'     => $this->identitySubmissions()->where('status', 'approved')->exists() || !empty($this->nik_masked),
                'liveness_verified' => $this->livenessChecks()->where('result', 'passed')->exists(),
                'status'            => ($this->identitySubmissions()->where('status', 'approved')->exists() || !empty($this->nik_masked)) ? 'verified' : 'unverified',
            ],
            'pending_signatures_count' => $this->documentInstances()->where('status', 'menunggu_tanda_tangan')->count(),
            'onboarding_status'    => $this->activeOnboardingCase?->status,
            'device_hash'          => $this->when($self || \App\Support\Access::admin(), $this->device_hash),
            'created_at'           => $this->created_at->toIso8601String(),
        ];
    }
}
