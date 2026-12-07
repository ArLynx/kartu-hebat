<?php

namespace App\Models;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Enums\SanggahanHasilPenilaian;
use App\Enums\SanggahanStatus;
use App\Traits\Auditable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Sanggahan extends Model
{
    use Auditable;

    protected $guarded = [];

    protected function casts(): array
    {
        return [
            'status' => SanggahanStatus::class,
            'decided_at' => 'datetime',
        ];
    }

    /**
     * Hasil penilaian ulang yang bisa dibaca operator kabupaten.
     */
    public function hasilPenilaian(): SanggahanHasilPenilaian
    {
        if ($this->status === SanggahanStatus::DIAJUKAN) {
            return SanggahanHasilPenilaian::BELUM_DIPUTUSKAN;
        }

        if ($this->status === SanggahanStatus::DITOLAK) {
            return SanggahanHasilPenilaian::TMS;
        }

        return match ($this->application?->status) {
            ApplicationStatus::SELEKSI_KABUPATEN,
            ApplicationStatus::DITERIMA,
            ApplicationStatus::DITOLAK => SanggahanHasilPenilaian::MS,
            ApplicationStatus::TMS => SanggahanHasilPenilaian::TMS,
            default => SanggahanHasilPenilaian::MENUNGGU_PENILAIAN_ULANG,
        };
    }

    /**
     * Antrean sanggahan yang terlihat oleh operator, lengkap dengan filter
     * daftar dan ekspor Excel.
     *
     * @param  array{periode_id?: int|string|null, application_type?: string|null, status?: string|null, hasil?: string|null, q?: string|null}  $filters
     */
    public function scopeFilteredQueue(Builder $query, User $user, array $filters = []): Builder
    {
        $applicationType = ApplicationType::tryFrom((string) ($filters['application_type'] ?? ''));
        $status = SanggahanStatus::tryFrom((string) ($filters['status'] ?? ''));
        $hasil = SanggahanHasilPenilaian::tryFrom((string) ($filters['hasil'] ?? ''));
        $periodeId = $filters['periode_id'] ?? null;
        $search = trim((string) ($filters['q'] ?? ''));

        return $query
            ->whereHas('application', fn (Builder $application) => $application->visibleTo($user))
            ->when(
                filled($periodeId),
                fn (Builder $query) => $query->where('periode_id', (int) $periodeId),
            )
            ->when(
                $applicationType !== null,
                fn (Builder $query) => $query->whereHas(
                    'application',
                    fn (Builder $application) => $application->where('application_type', $applicationType->value),
                ),
            )
            ->when(
                $status !== null,
                fn (Builder $query) => $query->where('status', $status->value),
            )
            ->when(
                $hasil !== null,
                fn (Builder $query) => $query->whereHasilPenilaian($hasil),
            )
            ->when($search !== '', function (Builder $query) use ($search): void {
                $like = '%'.$search.'%';

                $query->whereHas('application', function (Builder $application) use ($like): void {
                    $application
                        ->where('nomor_pengajuan', 'like', $like)
                        ->orWhereHas('mahasiswa', fn (Builder $student) => $student->where('name', 'like', $like));
                });
            });
    }

    public function scopeWhereHasilPenilaian(Builder $query, SanggahanHasilPenilaian $hasil): Builder
    {
        return match ($hasil) {
            SanggahanHasilPenilaian::BELUM_DIPUTUSKAN => $query
                ->where('status', SanggahanStatus::DIAJUKAN->value),
            SanggahanHasilPenilaian::MENUNGGU_PENILAIAN_ULANG => $query
                ->where('status', SanggahanStatus::DIKABULKAN->value)
                ->whereHas('application', fn (Builder $application) => $application
                    ->whereNotIn('status', [
                        ApplicationStatus::SELEKSI_KABUPATEN->value,
                        ApplicationStatus::DITERIMA->value,
                        ApplicationStatus::DITOLAK->value,
                        ApplicationStatus::TMS->value,
                    ])),
            SanggahanHasilPenilaian::MS => $query
                ->where('status', SanggahanStatus::DIKABULKAN->value)
                ->whereHas('application', fn (Builder $application) => $application
                    ->whereIn('status', [
                        ApplicationStatus::SELEKSI_KABUPATEN->value,
                        ApplicationStatus::DITERIMA->value,
                        ApplicationStatus::DITOLAK->value,
                    ])),
            SanggahanHasilPenilaian::TMS => $query->where(function (Builder $query): void {
                $query->where('status', SanggahanStatus::DITOLAK->value)
                    ->orWhere(function (Builder $query): void {
                        $query->where('status', SanggahanStatus::DIKABULKAN->value)
                            ->whereHas('application', fn (Builder $application) => $application
                                ->where('status', ApplicationStatus::TMS->value));
                    });
            }),
        };
    }

    public function application(): BelongsTo
    {
        return $this->belongsTo(Application::class);
    }

    public function periode(): BelongsTo
    {
        return $this->belongsTo(Periode::class);
    }

    public function submittedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'submitted_by');
    }

    public function decidedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'decided_by');
    }
}
