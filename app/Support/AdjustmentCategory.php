<?php

namespace App\Support;

/**
 * Kategori penyesuaian payroll per kejadian. Tanda nominal mengikuti kategori:
 * kasbon selalu potongan, tunjangan selalu tambahan, "lainnya" bebas.
 */
final class AdjustmentCategory
{
    public const LABELS = [
        'transport' => 'Uang transport',
        'backup' => 'Backup ke cabang lain',
        'insentif' => 'Insentif',
        'bonus' => 'Bonus',
        'kasbon' => 'Kasbon / potongan',
        'lainnya' => 'Lainnya',
    ];

    public static function label(?string $category, int $amount = 0): string
    {
        return self::LABELS[$category] ?? ($amount < 0 ? 'Kasbon / potongan' : 'Bonus');
    }

    public static function signed(string $category, int $amount): int
    {
        return match ($category) {
            'kasbon' => -abs($amount),
            'lainnya' => $amount,
            default => abs($amount),
        };
    }
}
