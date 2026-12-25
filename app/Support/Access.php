<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;

final class Access
{
    public static function admin(): bool
    {
        return auth()->user()?->role === 'admin';
    }

    public static function hr(): bool
    {
        return in_array(auth()->user()?->role, ['admin', 'hr'], true);
    }

    public static function approver(): bool
    {
        return in_array(auth()->user()?->role, ['admin', 'hr', 'approver'], true);
    }

    public static function auditor(): bool
    {
        return in_array(auth()->user()?->role, ['admin', 'auditor'], true);
    }

    public static function manager(): bool
    {
        return in_array(auth()->user()?->role, ['admin', 'hr', 'manager', 'brand_admin'], true);
    }

    /**
     * Admin HRD satu brand (anak usaha): hak HRD penuh, hanya untuk cabang brand-nya.
     */
    public static function brandAdmin(): bool
    {
        return auth()->user()?->role === 'brand_admin';
    }

    /**
     * Cabang milik brand admin brand yang sedang login (dimuat sekali per request).
     *
     * @return array<int, int>
     */
    public static function brandBranchIds(): array
    {
        $user = auth()->user();
        if (! $user || $user->role !== 'brand_admin' || ! $user->brand_id) {
            return [];
        }
        $key = 'access.brand_branches.' . $user->id;
        $cached = request()->attributes->get($key);
        if ($cached === null) {
            $cached = DB::table('branches')->where('brand_id', $user->brand_id)->pluck('id')->map(fn ($id) => (int) $id)->all();
            request()->attributes->set($key, $cached);
        }

        return $cached;
    }

    /**
     * Pembatasan cabang untuk halaman HRD (karyawan, payroll, SP, rekap):
     * null = semua cabang (Super Admin/HR pusat), atau daftar cabang brand.
     *
     * @return array<int, int>|null
     */
    public static function scopedBranchIds(): ?array
    {
        return self::brandAdmin() ? self::brandBranchIds() : null;
    }

    /**
     * Pembatasan cabang untuk halaman operasional yang dulu "admin semua, lainnya
     * cabang sendiri": null = semua (Super Admin), brand admin = cabang brand,
     * lainnya = cabang sendiri.
     *
     * @return array<int, int>|null
     */
    public static function listBranchIds(): ?array
    {
        if (self::admin()) {
            return null;
        }
        if (self::brandAdmin()) {
            return self::brandBranchIds();
        }

        return [(int) auth()->user()?->branch_id];
    }

    /**
     * Daftar cabang untuk pilihan di halaman HRD sesuai pembatasan brand.
     */
    public static function scopedBranches(): \Illuminate\Support\Collection
    {
        $ids = self::scopedBranchIds();

        return \App\Models\Branch::query()->when($ids !== null, fn ($q) => $q->whereIn('id', $ids ?: [-1]))->orderBy('name')->get();
    }

    /**
     * Cabang untuk halaman operasional sesuai listBranchIds() (Super Admin: semua).
     */
    public static function listBranches(): \Illuminate\Support\Collection
    {
        $ids = self::listBranchIds();

        return \App\Models\Branch::query()->when($ids !== null, fn ($q) => $q->whereIn('id', $ids ?: [-1]))->orderBy('name')->get();
    }

    /**
     * Cabang bawaan halaman: cabang sendiri, atau cabang pertama brand untuk brand admin.
     */
    public static function defaultBranchId(): ?int
    {
        $own = auth()->user()?->branch_id;
        if ($own && self::branch((int) $own)) {
            return (int) $own;
        }
        $ids = self::listBranchIds();

        return $ids ? (int) $ids[0] : ($own ? (int) $own : null);
    }

    public static function branch(int $branchId): bool
    {
        if (self::admin() || self::hr()) {
            return true;
        }
        if (self::brandAdmin()) {
            return in_array($branchId, self::brandBranchIds(), true);
        }

        return self::manager() && (int) auth()->user()?->branch_id === $branchId;
    }

    public static function employee(int $userId): bool
    {
        if (self::admin() || self::hr() || auth()->id() === $userId) {
            return true;
        }
        $branchId = DB::table('users')->where('id', $userId)->value('branch_id');
        if (self::brandAdmin()) {
            return $branchId !== null && in_array((int) $branchId, self::brandBranchIds(), true);
        }

        return self::manager() && (int) $branchId === (int) auth()->user()?->branch_id;
    }

    public static function canViewSensitiveDocuments(int $userId): bool
    {
        // KTP, data biometrik/foto wajah, dan data sensitif hanya boleh dibuka oleh Admin, HR, Auditor, atau pemilik akun
        if (self::admin() || self::hr() || self::auditor()) {
            return true;
        }

        return auth()->id() === $userId;
    }

    public static function canManageTemplates(): bool
    {
        return self::admin() || self::hr();
    }

    public static function canApproveTemplates(): bool
    {
        return self::admin() || in_array(auth()->user()?->role, ['approver', 'hr'], true);
    }

    public static function canPublishTemplates(): bool
    {
        return self::admin() || auth()->user()?->role === 'approver';
    }

    public static function canManageOrgChart(): bool
    {
        return self::admin() || self::hr();
    }

    public static function canManageEmployees(): bool
    {
        $user = auth()->user();
        if (!$user) return false;
        return self::admin() || self::hr() || self::brandAdmin() || $user->hasCapability('employee:manage');
    }

    /**
     * Peran yang boleh diberikan pengguna saat ini. Admin brand hanya membuat
     * manajer/karyawan di brand-nya; admin brand hanya dibuat oleh admin/HR pusat.
     *
     * @return array<int, string>
     */
    public static function assignableRoles(): array
    {
        if (self::admin()) {
            return ['admin', 'brand_admin', 'manager', 'employee'];
        }
        if (self::hr()) {
            return ['brand_admin', 'manager', 'employee'];
        }

        // Admin brand dan pemegang kapabilitas employee:manage hanya membuat manajer/karyawan.
        return ['manager', 'employee'];
    }

    /**
     * Boleh mengubah, mereset password, atau menonaktifkan akun target?
     * Akun Super Admin hanya bisa diubah Super Admin; akun HR dan admin brand
     * hanya oleh HR/Super Admin; admin brand hanya manajer/karyawan di brand-nya.
     */
    public static function canTouchAccount(\App\Models\User $target): bool
    {
        if (self::admin()) {
            return true;
        }
        if ($target->role === 'admin') {
            return false;
        }
        if (self::brandAdmin()) {
            return self::employee($target->id) && in_array($target->role, ['manager', 'employee'], true);
        }
        if (in_array($target->role, ['hr', 'brand_admin'], true)) {
            return in_array(auth()->user()?->role, ['hr'], true);
        }

        return true;
    }

    public static function canManagePayroll(): bool
    {
        $user = auth()->user();
        if (!$user) return false;
        return self::admin() || self::hr() || self::brandAdmin() || $user->hasCapability('payroll:manage');
    }

    public static function canReviewAttendance(): bool
    {
        $user = auth()->user();
        if (!$user) return false;
        return self::admin() || self::hr() || self::manager() || $user->hasCapability('attendance:review');
    }
}
