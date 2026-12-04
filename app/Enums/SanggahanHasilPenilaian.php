<?php

namespace App\Enums;

enum SanggahanHasilPenilaian: string
{
    case BELUM_DIPUTUSKAN = 'belum_diputuskan';
    case MENUNGGU_PENILAIAN_ULANG = 'menunggu_penilaian_ulang';
    case MS = 'ms';
    case TMS = 'tms';

    public function label(): string
    {
        return match ($this) {
            self::BELUM_DIPUTUSKAN => 'Belum diputuskan',
            self::MENUNGGU_PENILAIAN_ULANG => 'Menunggu penilaian ulang',
            self::MS => 'MS',
            self::TMS => 'TMS',
        };
    }

    public function tone(): string
    {
        return match ($this) {
            self::BELUM_DIPUTUSKAN => 'neutral',
            self::MENUNGGU_PENILAIAN_ULANG => 'warning',
            self::MS => 'success',
            self::TMS => 'danger',
        };
    }
}
