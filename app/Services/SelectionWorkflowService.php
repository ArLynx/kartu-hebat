<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Enums\SanggahanStatus;
use App\Exports\CandidatesExport;
use App\Exports\CandidatesWorkbookExport;
use App\Exports\TmsCandidatesExport;
use App\Imports\SelectionDecisionImport;
use App\Models\Announcement;
use App\Models\Application;
use App\Models\Selection;
use App\Models\User;
use App\Models\VerificationLog;
use App\Notifications\ApplicationStatusChanged;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Maatwebsite\Excel\Facades\Excel;

class SelectionWorkflowService
{
    public function __construct(
        private readonly SelectionScoringService $scoring,
        private readonly SelectionDecisionPlanner $planner,
        private readonly SelectionQuotaResolver $quotaResolver,
    ) {}

    public function exportCandidates(
        User $operator,
        ?ApplicationType $type = null,
        ?int $jalurBeasiswaId = null,
    ): CandidatesExport {
        return new CandidatesExport((int) $operator->kabupaten_id, $type, $jalurBeasiswaId);
    }

    public function exportCandidatesWorkbook(User $operator): CandidatesWorkbookExport
    {
        return new CandidatesWorkbookExport((int) $operator->kabupaten_id);
    }

    public function exportTmsCandidates(
        User $operator,
        ?string $periode = null,
        ?ApplicationType $type = null,
        ?int $jalurBeasiswaId = null,
    ): TmsCandidatesExport {
        return new TmsCandidatesExport(
            (int) $operator->kabupaten_id,
            $periode,
            $type,
            $jalurBeasiswaId,
        );
    }

    public function importDecisionsFromExcel(
        User $operator,
        UploadedFile $excelFile,
        ?string $period = null,
    ): int {
        $period ??= (string) config('kartu_hebat.current_period');
        $import = new SelectionDecisionImport;
        Excel::import($import, $excelFile);
        $rows = $import->getRows();

        if ($rows->isEmpty()) {
            throw ValidationException::withMessages([
                'excel_file' => 'Berkas Excel tidak memuat baris data kandidat.',
            ]);
        }

        $applications = Application::query()
            ->visibleTo($operator)
            ->where('periode', $period)
            ->whereIn('status', [
                ApplicationStatus::SELEKSI_KABUPATEN->value,
                ApplicationStatus::DITERIMA->value,
                ApplicationStatus::DITOLAK->value,
            ])
            ->with(['mahasiswa.profile', 'selection', 'pendaftaran.pendidikan'])
            ->get()
            ->keyBy('nomor_pengajuan');

        $entries = [];

        foreach ($rows as $index => $row) {
            $rowArray = $row instanceof Collection ? $row->toArray() : (array) $row;
            $rowNum = $index + 2;

            $appNumber = trim((string) ($rowArray['nomor_pengajuan'] ?? $rowArray['nomor'] ?? ''));
            if ($appNumber === '') {
                continue;
            }

            $application = $applications->get($appNumber);
            if (! $application) {
                throw ValidationException::withMessages([
                    'excel_file' => "Baris ke-{$rowNum}: Nomor pengajuan '{$appNumber}' tidak ditemukan pada daftar seleksi aktif wilayah Anda.",
                ]);
            }

            if ($application->selection?->published_at) {
                throw ValidationException::withMessages([
                    'excel_file' => "Baris ke-{$rowNum} (Nomor {$appNumber}): Hasil seleksi sudah pernah dipublikasikan dan tidak dapat diubah (termasuk besaran UKT).",
                ]);
            }

            $rawDecision = strtoupper(trim((string) ($rowArray['keputusan'] ?? $rowArray['status'] ?? '')));
            $decision = null;

            if ($rawDecision !== '') {
                $decision = match ($rawDecision) {
                    'DITERIMA', 'TERIMA', 'LOLOS', 'LULUS' => ApplicationStatus::DITERIMA,
                    'DITOLAK', 'TOLAK', 'TIDAK LOLOS', 'TIDAK LULUS' => ApplicationStatus::DITOLAK,
                    default => throw ValidationException::withMessages([
                        'excel_file' => "Baris ke-{$rowNum} (Nomor {$appNumber}): Nilai keputusan '{$rawDecision}' tidak valid. Gunakan 'DITERIMA' atau 'DITOLAK'.",
                    ]),
                };
            }

            $notes = isset($rowArray['catatan_internal']) ? trim((string) $rowArray['catatan_internal']) : null;
            if ($notes === '') {
                $notes = null;
            }

            if ($decision === ApplicationStatus::DITOLAK && $notes === null) {
                throw ValidationException::withMessages([
                    'excel_file' => "Baris ke-{$rowNum} (Nomor {$appNumber}): Kolom catatan_internal wajib diisi untuk keputusan DITOLAK agar mahasiswa mengetahui alasan penolakan.",
                ]);
            }

            $rawUkt = $rowArray['ukt'] ?? $rowArray['nominal_ukt'] ?? $rowArray['besaran_ukt'] ?? null;
            $ukt = $this->parseImportedUkt($rawUkt, $rowNum, $appNumber);

            if ($decision === null && $ukt === null) {
                throw ValidationException::withMessages([
                    'excel_file' => "Baris ke-{$rowNum} (Nomor {$appNumber}): Kolom keputusan wajib diisi, atau isi kolom UKT untuk koreksi UKT saja.",
                ]);
            }

            if ($ukt !== null && ! $application->pendaftaran?->pendidikan) {
                throw ValidationException::withMessages([
                    'excel_file' => "Baris ke-{$rowNum} (Nomor {$appNumber}): Data pendidikan mahasiswa tidak ditemukan sehingga UKT tidak dapat diperbarui.",
                ]);
            }

            $entries[$application->id] = [
                'application' => $application,
                'decision' => $decision,
                'notes' => $notes,
                'ukt' => $ukt,
            ];
        }

        if ($entries === []) {
            throw ValidationException::withMessages([
                'excel_file' => 'Tidak ada nomor pengajuan valid yang dapat diproses dari berkas Excel.',
            ]);
        }

        $decisionEntries = collect($entries)
            ->filter(fn (array $item): bool => $item['decision'] !== null);

        $acceptedCounts = $decisionEntries
            ->filter(fn (array $item): bool => $item['decision'] === ApplicationStatus::DITERIMA)
            ->countBy(fn (array $item): string => $item['application']->application_type?->value ?? 'UNKNOWN')
            ->all();

        $decisionApplicationIds = $decisionEntries->keys()->all();

        // Validasi kuota per jenis, termasuk keputusan yang sudah tersimpan
        foreach ($acceptedCounts as $typeValue => $count) {
            $track = ApplicationType::tryFrom($typeValue);
            if (! $track) {
                continue;
            }

            $quota = $this->quotaResolver->forType($track, $period);
            $existingAccepted = Selection::query()
                ->whereHas('application', fn ($query) => $query
                    ->visibleTo($operator)
                    ->where('periode', $period)
                    ->where('application_type', $track->value)
                    ->whereNotIn('id', $decisionApplicationIds))
                ->whereManualDecision(ApplicationStatus::DITERIMA)
                ->count();

            $totalAccepted = $existingAccepted + $count;

            if ($totalAccepted > $quota) {
                throw ValidationException::withMessages([
                    'excel_file' => "Jumlah keputusan DITERIMA untuk jalur {$track->label()} ({$totalAccepted} orang termasuk keputusan yang sudah tersimpan) melebihi kuota maksimal ({$quota} orang).",
                ]);
            }
        }

        DB::transaction(function () use ($operator, $entries, $period): void {
            $now = now();
            $hasDecisionUpdates = false;

            foreach ($entries as $item) {
                /** @var Application $application */
                $application = $item['application'];
                /** @var ApplicationStatus|null $target */
                $target = $item['decision'];
                $notes = $item['notes'];
                $newUkt = $item['ukt'];

                if ($target !== null) {
                    $hasDecisionUpdates = true;

                    Selection::query()->updateOrCreate(
                        ['application_id' => $application->id],
                        [
                            'manual_decision' => $target->value,
                            'notes' => $notes,
                            'decided_by' => $operator->id,
                            'decided_at' => $now,
                        ],
                    );

                    VerificationLog::query()->create([
                        'application_id' => $application->id,
                        'actor_id' => $operator->id,
                        'from_status' => $application->status->value,
                        'to_status' => $application->status->value,
                        'action' => 'selection_decision_recorded',
                        'notes' => $notes,
                        'metadata' => [
                            'manual_decision' => $target->value,
                            'source' => 'excel_import',
                            'application_type' => $application->application_type?->value,
                        ],
                        'created_at' => $now,
                    ]);
                }

                if ($newUkt !== null) {
                    $pendidikan = $application->pendaftaran?->pendidikan;
                    $oldUkt = $pendidikan?->nominal_ukt !== null
                        ? (int) round((float) $pendidikan->nominal_ukt)
                        : null;

                    if ($pendidikan !== null && $oldUkt !== $newUkt) {
                        $pendidikan->update(['nominal_ukt' => $newUkt]);

                        VerificationLog::query()->create([
                            'application_id' => $application->id,
                            'actor_id' => $operator->id,
                            'from_status' => $application->status->value,
                            'to_status' => $application->status->value,
                            'action' => 'selection_ukt_adjusted',
                            'notes' => 'UKT disesuaikan melalui impor Excel: '
                                .($oldUkt !== null ? 'Rp '.number_format($oldUkt, 0, ',', '.') : '-')
                                .' menjadi Rp '.number_format($newUkt, 0, ',', '.'),
                            'metadata' => [
                                'source' => 'excel_import',
                                'old_ukt' => $oldUkt,
                                'new_ukt' => $newUkt,
                            ],
                            'created_at' => $now,
                        ]);
                    }
                }
            }

            if ($hasDecisionUpdates) {
                $this->scoring->recalculateRanking($operator->kabupaten_id, $period);
            }
        });

        return count($entries);
    }

    private function parseImportedUkt(mixed $value, int $rowNum, string $appNumber): ?int
    {
        $invalidMessage = "Baris ke-{$rowNum} (Nomor {$appNumber}): Nilai UKT tidak valid. Gunakan bilangan bulat rupiah tanpa desimal, misalnya 3500000.";

        if ($value === null) {
            return null;
        }

        if (is_int($value)) {
            $parsed = $value;
        } elseif (is_float($value)) {
            if (! is_finite($value) || floor($value) !== $value) {
                throw ValidationException::withMessages(['excel_file' => $invalidMessage]);
            }

            $parsed = (int) $value;
        } else {
            $text = trim((string) $value);

            if ($text === '' || $text === '-' || $text === '—') {
                return null;
            }

            $text = preg_replace('/^rp\.?\s*/i', '', $text) ?? $text;
            $text = preg_replace('/\s+/', '', $text) ?? $text;

            if (preg_match('/^\d+$/', $text) === 1) {
                $parsed = (int) $text;
            } elseif (preg_match('/^\d{1,3}(?:([.,])\d{3})(?:\1\d{3})*$/', $text, $matches) === 1) {
                $parsed = (int) str_replace($matches[1], '', $text);
            } else {
                throw ValidationException::withMessages(['excel_file' => $invalidMessage]);
            }
        }

        if ($parsed < 0 || $parsed > 9999999999999) {
            throw ValidationException::withMessages(['excel_file' => $invalidMessage]);
        }

        return $parsed;
    }

    public function publishDecisions(
        User $operator,
        UploadedFile $skPdfFile,
        ?string $announcementTitle = null,
        ?string $period = null,
    ): int {
        $period ??= (string) config('kartu_hebat.current_period');

        $applications = Application::query()
            ->visibleTo($operator)
            ->where('periode', $period)
            ->when(
                $period !== config('kartu_hebat.current_period'),
                fn ($query) => $query->whereHas(
                    'sanggahan',
                    fn ($sanggahan) => $sanggahan->where('status', SanggahanStatus::DIKABULKAN->value),
                ),
            )
            ->whereIn('status', [
                ApplicationStatus::SELEKSI_KABUPATEN->value,
                ApplicationStatus::DITERIMA->value,
                ApplicationStatus::DITOLAK->value,
            ])
            ->with([
                'mahasiswa.profile',
                'selection',
                'sanggahan',
                'pendaftaran.pendidikan',
                'pendaftaran.prestasis',
                'agencyVerifications',
            ])
            ->get();

        if ($applications->isEmpty()) {
            throw ValidationException::withMessages([
                'publication' => 'Tidak ada pengajuan pada antrean seleksi yang siap dipublikasikan.',
            ]);
        }

        $decisions = [];

        foreach (ApplicationType::cases() as $track) {
            $trackApps = $applications
                ->filter(fn (Application $app): bool => $app->application_type === $track || $app->application_type?->value === $track->value)
                ->values();

            $trackApps->each(function (Application $application): void {
                if ($application->selection?->manualDecisionStatus() === null && filled($application->selection?->manual_decision)) {
                    throw ValidationException::withMessages([
                        'publication' => 'Keputusan internal kandidat '.$application->nomor_pengajuan.' tidak dikenali: '.$application->selection->manual_decision.'.',
                    ]);
                }
            });

            $quota = $this->quotaResolver->forType($track, $period);
            $plannedDecisions = $this->planner->plan($trackApps, $track, $quota);

            foreach ($trackApps as $application) {
                $decisions[$application->id] = [
                    'application' => $application,
                    'decision' => $plannedDecisions[$application->id],
                    'notes' => $application->selection?->notes,
                ];
            }
        }

        $isCorrection = Announcement::query()
            ->where('slug', 'hasil-seleksi-'.Str::slug($period))
            ->exists();

        $unpublished = collect($decisions)
            ->filter(fn (array $item): bool => $item['application']->selection?->published_at === null)
            ->all();

        return $this->executePublication(
            $operator,
            $unpublished,
            $skPdfFile,
            $announcementTitle,
            $period,
            $isCorrection,
        );
    }

    // Alias kompatibilitas
    public function publishFromExcel(
        User $operator,
        UploadedFile $excelFile,
        UploadedFile $skPdfFile,
        ?string $announcementTitle = null,
        ?string $period = null,
    ): int {
        $this->importDecisionsFromExcel($operator, $excelFile, $period);

        return $this->publishDecisions($operator, $skPdfFile, $announcementTitle, $period);
    }

    // Alias kompatibilitas
    public function publishAutomatic(
        User $operator,
        UploadedFile $skPdfFile,
        ?string $announcementTitle = null,
        ?string $period = null,
    ): int {
        return $this->publishDecisions($operator, $skPdfFile, $announcementTitle, $period);
    }

    /**
     * @param  array<int, array{application: Application, decision: ApplicationStatus, notes: ?string}>  $decisions
     */
    private function executePublication(
        User $operator,
        array $decisions,
        UploadedFile $skPdfFile,
        ?string $announcementTitle,
        string $period,
        bool $isCorrection = false,
    ): int {
        if ($decisions === []) {
            return 0;
        }

        return DB::transaction(function () use ($operator, $decisions, $skPdfFile, $announcementTitle, $period, $isCorrection): int {
            $publishedAt = now();
            $skPath = $skPdfFile->storePubliclyAs(
                'announcements',
                'sk-penetapan-'.Str::slug($period).'-'.Str::uuid().'.pdf',
                'public',
            );

            foreach ($decisions as $item) {
                /** @var Application $application */
                $application = $item['application'];
                /** @var ApplicationStatus $target */
                $target = $item['decision'];
                $notes = $item['notes'];
                $from = $application->status;

                Selection::query()->updateOrCreate(
                    ['application_id' => $application->id],
                    [
                        'manual_decision' => $target->value,
                        'notes' => $notes,
                        'decided_by' => $operator->id,
                        'decided_at' => $publishedAt,
                        'published_at' => $publishedAt,
                    ],
                );

                $application->update([
                    'status' => $target,
                    'catatan' => $target === ApplicationStatus::DITERIMA ? null : $notes,
                    'locked_at' => $publishedAt,
                ]);

                VerificationLog::query()->create([
                    'application_id' => $application->id,
                    'actor_id' => $operator->id,
                    'from_status' => $from->value,
                    'to_status' => $target->value,
                    'action' => 'selection_result_published',
                    'notes' => $notes,
                    'metadata' => [
                        'application_type' => $application->application_type?->value,
                        'manual_decision' => $target->value,
                    ],
                    'created_at' => $publishedAt,
                ]);

                $application->mahasiswa->notify(new ApplicationStatusChanged(
                    $application->fresh(),
                    'Hasil seleksi beasiswa telah dipublikasikan',
                    'Hasil resmi pengajuan '.$application->nomor_pengajuan.' telah ditetapkan sebagai '.$target->label().'.',
                    route('mahasiswa.dashboard', absolute: false),
                ));
            }

            $announcement = $isCorrection
                ? [
                    'slug' => 'hasil-seleksi-'.Str::slug($period).'-perbaikan-'.$publishedAt->format('YmdHis').'-'.Str::lower(Str::random(6)),
                    'title' => $announcementTitle ?: 'Penetapan Perbaikan Hasil Seleksi Kartu Hebat Mahasiswa Periode '.$period,
                    'excerpt' => 'Penetapan perbaikan hasil seleksi Kartu Hebat Mahasiswa periode '.$period.' telah dipublikasikan.',
                    'body' => 'Pengumuman perbaikan dan Surat Keputusan (SK) penetapan penerima beasiswa dapat diunduh pada tautan berkas terlampir.',
                ]
                : [
                    'slug' => 'hasil-seleksi-'.Str::slug($period),
                    'title' => $announcementTitle ?: 'Pengumuman Hasil Seleksi Kartu Hebat Mahasiswa Periode '.$period,
                    'excerpt' => 'Hasil resmi seleksi Kartu Hebat Mahasiswa periode '.$period.' telah dipublikasikan.',
                    'body' => 'Pengumuman resmi dan Surat Keputusan (SK) penetapan penerima beasiswa dapat diunduh pada tautan berkas terlampir.',
                ];

            Announcement::query()->updateOrCreate(
                ['slug' => $announcement['slug']],
                $announcement + [
                    'type' => 'hasil',
                    'attachment_path' => $skPath,
                    'is_active' => true,
                    'published_at' => $publishedAt,
                    'created_by' => $operator->id,
                ],
            );

            return count($decisions);
        });
    }

    public function recordDecision(
        Application $application,
        ApplicationStatus $decision,
        User $operator,
        ?string $notes = null,
    ): Selection {
        if (! $application->application_type) {
            throw ValidationException::withMessages([
                'decision' => 'Jalur pengajuan kandidat belum ditetapkan.',
            ]);
        }

        $existingSelection = $application->selection;
        if ($existingSelection?->published_at) {
            throw ValidationException::withMessages([
                'decision' => 'Hasil yang sudah dipublikasikan tidak dapat diubah dari halaman ini.',
            ]);
        }

        return DB::transaction(function () use ($application, $decision, $operator, $notes, $existingSelection): Selection {
            if ($decision === ApplicationStatus::DITERIMA && ! $this->quotaAvailable($operator, $application, $existingSelection)) {
                throw ValidationException::withMessages([
                    'decision' => 'Kuota jalur '.$application->application_type->label().' sudah terpenuhi.',
                ]);
            }

            $selection = $application->selection;
            if (! $selection) {
                $selection = $this->scoring->calculate($application, $operator->id);
            }

            $selection->update([
                'manual_decision' => $decision->value,
                'notes' => $notes,
                'decided_by' => $operator->id,
                'decided_at' => now(),
            ]);

            VerificationLog::query()->create([
                'application_id' => $application->id,
                'actor_id' => $operator->id,
                'from_status' => $application->status->value,
                'to_status' => $application->status->value,
                'action' => 'selection_decision_recorded',
                'notes' => $notes,
                'metadata' => [
                    'manual_decision' => $decision->value,
                    'application_type' => $application->application_type->value,
                ],
                'created_at' => now(),
            ]);

            $this->scoring->recalculateRanking(
                $operator->kabupaten_id,
                $application->periode,
                applicationType: $application->application_type,
            );

            return $selection->fresh();
        });
    }

    private function quotaAvailable(User $operator, Application $application, ?Selection $existingSelection): bool
    {
        $acceptedCount = Selection::query()
            ->whereHas('application', fn ($query) => $query
                ->visibleTo($operator)
                ->where('periode', $application->periode)
                ->where('application_type', $application->application_type->value))
            ->when($existingSelection, fn ($query) => $query->where('id', '!=', $existingSelection->id))
            ->whereManualDecision(ApplicationStatus::DITERIMA)
            ->lockForUpdate()
            ->count();

        return $acceptedCount < $this->quotaResolver->forType($application->application_type, $application->periode);
    }

    public function recalculateRanking(
        ?int $kabupatenId = null,
        ?string $period = null,
        ?ApplicationType $applicationType = null,
    ): Collection {
        return $this->scoring->recalculateRanking($kabupatenId, $period, $applicationType);
    }
}
