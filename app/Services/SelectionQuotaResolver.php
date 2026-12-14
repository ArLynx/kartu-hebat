<?php

namespace App\Services;

use App\Enums\ApplicationType;
use App\Models\KategoriBeasiswa;

class SelectionQuotaResolver
{
    /**
     * Resolve the quota for an application type in a period.
     *
     * Categories are the source of truth once they exist for the period; the
     * configuration remains a fallback for legacy periods or installations
     * that have not configured categories yet.
     */
    public function forType(ApplicationType $type, ?string $periode = null): int
    {
        $periode = $periode ?: (string) config('kartu_hebat.current_period');

        $quotas = KategoriBeasiswa::query()
            ->where('application_type', $type->value)
            ->whereHas('periode', fn ($query) => $query->where('nama', $periode))
            ->pluck('kuota');

        if ($quotas->isNotEmpty()) {
            return (int) $quotas->sum();
        }

        return $type->defaultQuota();
    }
}
