<?php

namespace App\Exports;

use App\Enums\ApplicationType;
use App\Enums\VerificationDecision;
use App\Models\Application;
use App\Models\Sanggahan;
use App\Models\User;
use App\Services\AgencyVerificationService;
use Illuminate\Database\Eloquent\Builder;
use Maatwebsite\Excel\Concerns\FromQuery;
use Maatwebsite\Excel\Concerns\ShouldAutoSize;
use Maatwebsite\Excel\Concerns\WithColumnFormatting;
use Maatwebsite\Excel\Concerns\WithCustomValueBinder;
use Maatwebsite\Excel\Concerns\WithHeadings;
use Maatwebsite\Excel\Concerns\WithMapping;
use Maatwebsite\Excel\Concerns\WithTitle;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Cell\Coordinate;
use PhpOffice\PhpSpreadsheet\Cell\DataType;
use PhpOffice\PhpSpreadsheet\Cell\DefaultValueBinder;
use PhpOffice\PhpSpreadsheet\Style\NumberFormat;

class SanggahanExport implements FromQuery, ShouldAutoSize, WithColumnFormatting, WithCustomValueBinder, WithHeadings, WithMapping, WithTitle
{
    private int $rowNumber = 0;

    /** @var array<int, string>|null */
    private ?array $textColumns = null;

    /**
     * @param  array{periode_id?: int|string|null, application_type?: string|null, status?: string|null, hasil?: string|null, q?: string|null}  $filters
     */
    public function __construct(
        private readonly User $user,
        private readonly array $filters = [],
        private readonly ?string $sheetTitle = null,
    ) {}

    public function query(): Builder
    {
        return Sanggahan::query()
            ->filteredQueue($this->user, $this->filters)
            ->with([
                'application.mahasiswa.profile.village.kecamatan',
                'application.pendaftaran.jalurBeasiswa',
                'application.pendaftaran.pendidikan',
                'application.agencyVerifications',
                'application.verificationLogs' => fn ($query) => $query->where('action', 'sanggahan_granted'),
                'periode',
                'decidedBy',
            ])
            ->latest('id');
    }

    /**
     * @return array<int, string>
     */
    public function headings(): array
    {
        return [
            'No',
            'Nomor Pengajuan',
            'Tanggal Pengajuan',
            'Nama Mahasiswa',
            'NIK',
            'NIM',
            'Universitas',
            'Program Studi',
            'Semester',
            'IPK',
            'UKT',
            'Jenis Beasiswa',
            'Kategori Beasiswa',
            'Kecamatan',
            'Desa/Kelurahan',
            'Periode',
            'Desil',
            'Status Sanggahan',
            'Hasil Penilaian Ulang',
            'Status Pengajuan',
            'Dinas Penolak (TMS)',
            'Alasan Penolakan Dinas',
            'Uraian Sanggahan',
            'Catatan Keputusan',
            'Diputuskan Oleh',
            'Tanggal Keputusan',
        ];
    }

    public function map($sanggahan): array
    {
        $this->rowNumber++;

        $application = $sanggahan->application;
        $profile = $application?->mahasiswa?->profile;
        [$dinasPenolak, $alasanPenolakan] = $this->rejectionDetails($sanggahan);

        return [
            $this->rowNumber,
            $application?->nomor_pengajuan ?? '-',
            $application?->submitted_at?->format('d/m/Y H:i') ?? '-',
            $application?->mahasiswa?->name ?? '-',
            $profile?->nik ?? '-',
            $profile?->nim ?? '-',
            $profile?->universitas ?? '-',
            $profile?->program_studi ?? '-',
            $profile?->semester ?? '-',
            $profile?->ipk !== null ? (float) $profile->ipk : '-',
            $application?->pendaftaran?->pendidikan?->nominal_ukt !== null
                ? (float) $application->pendaftaran->pendidikan->nominal_ukt
                : '-',
            $application?->application_type?->label() ?? '-',
            $application?->pendaftaran?->jalurBeasiswa?->nama ?? '-',
            $profile?->village?->kecamatan?->name ?? '-',
            $profile?->village?->display_name ?? '-',
            $sanggahan->periode?->nama ?? '-',
            $this->desil($application),
            $sanggahan->status->label(),
            $sanggahan->hasilPenilaian()->label(),
            $application?->status?->label() ?? '-',
            $dinasPenolak,
            $alasanPenolakan,
            $sanggahan->uraian,
            $sanggahan->catatan_keputusan ?? '-',
            $sanggahan->decidedBy?->name ?? '-',
            $sanggahan->decided_at?->format('d/m/Y H:i') ?? '-',
        ];
    }

    public function title(): string
    {
        return $this->sheetTitle ?? 'Rekap Sanggahan';
    }

    public function filename(): string
    {
        if ($this->activeFilters() === []) {
            return 'rekap-sanggahan-semua-data.xlsx';
        }

        $periode = $this->filters['periode_id'] ?? null;
        $type = ApplicationType::tryFrom((string) ($this->filters['application_type'] ?? ''));

        return 'rekap-sanggahan-'
            .(filled($periode) ? 'periode-'.$periode : 'semua-periode')
            .'-'.($type ? strtolower($type->value) : 'semua-jenis')
            .'.xlsx';
    }

    /**
     * @return array<string, string>
     */
    public function columnFormats(): array
    {
        $formats = [];

        foreach ($this->textColumns() as $column) {
            $formats[$column] = NumberFormat::FORMAT_TEXT;
        }

        return $formats;
    }

    public function bindValue(Cell $cell, $value): bool
    {
        if (in_array($cell->getColumn(), $this->textColumns(), true)) {
            $cell->setValueExplicit((string) $value, DataType::TYPE_STRING);

            return true;
        }

        return (new DefaultValueBinder)->bindValue($cell, $value);
    }

    /**
     * @return array<string, mixed>
     */
    private function activeFilters(): array
    {
        return array_filter($this->filters, fn ($value): bool => filled($value));
    }

    private function desil(?Application $application): int|string
    {
        if (! $application) {
            return '-';
        }

        $sosialVerification = $application->agencyVerifications
            ->firstWhere('agency', AgencyVerificationService::STAGE_SOSIAL);

        $desil = data_get($sosialVerification?->metadata, 'desil')
            ?? $application->mahasiswa?->profile?->desil_sosial;

        return filled($desil) ? (int) $desil : '-';
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function rejectionDetails(Sanggahan $sanggahan): array
    {
        $application = $sanggahan->application;

        if (! $application) {
            return ['-', '-'];
        }

        $tmsVerifications = $application->agencyVerifications
            ->where('decision', VerificationDecision::TMS);

        if ($tmsVerifications->isNotEmpty()) {
            $agencies = $tmsVerifications
                ->map(fn ($verification) => AgencyVerificationService::stageLabel($verification->agency))
                ->unique()
                ->implode(', ');

            $notes = $tmsVerifications
                ->filter(fn ($verification) => filled($verification->notes))
                ->map(fn ($verification) => AgencyVerificationService::stageLabel($verification->agency).': '.$verification->notes)
                ->implode('; ');

            return [$agencies ?: '-', $notes ?: '-'];
        }

        $grantedLog = $application->verificationLogs
            ->where('action', 'sanggahan_granted')
            ->sortByDesc('id')
            ->first();

        $metadata = $grantedLog?->metadata ?? [];
        $annulledVerifications = collect($metadata['annulled_verifications'] ?? []);
        $annulledAgencies = collect($metadata['annulled_agencies'] ?? []);

        if ($annulledVerifications->isEmpty() && $annulledAgencies->isNotEmpty()) {
            $annulledVerifications = $annulledAgencies->map(fn ($agency): array => [
                'agency' => $agency,
                'agency_label' => AgencyVerificationService::stageLabel($agency),
                'notes' => $sanggahan->catatan_keputusan,
            ]);
        }

        if ($annulledVerifications->isNotEmpty()) {
            $agencies = $annulledVerifications
                ->map(fn (array $verification) => $verification['agency_label'] ?? AgencyVerificationService::stageLabel($verification['agency']))
                ->unique()
                ->implode(', ');

            $notes = $annulledVerifications
                ->filter(fn (array $verification) => filled($verification['notes'] ?? null))
                ->map(fn (array $verification) => ($verification['agency_label'] ?? AgencyVerificationService::stageLabel($verification['agency'])).': '.$verification['notes'])
                ->implode('; ');

            return [$agencies ?: '-', $notes ?: '-'];
        }

        $fallbackNotes = $sanggahan->catatan_keputusan ?? $application->catatan;

        return ['-', filled($fallbackNotes) ? $fallbackNotes : '-'];
    }

    /**
     * @return array<int, string>
     */
    private function textColumns(): array
    {
        if ($this->textColumns !== null) {
            return $this->textColumns;
        }

        $this->textColumns = [];

        foreach (['NIK', 'NIM'] as $heading) {
            $index = array_search($heading, $this->headings(), true);

            if ($index !== false) {
                $this->textColumns[] = Coordinate::stringFromColumnIndex($index + 1);
            }
        }

        return $this->textColumns;
    }
}
