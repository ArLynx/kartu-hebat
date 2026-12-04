<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Enums\DocumentVerificationResult;
use App\Enums\UserRole;
use App\Enums\VerificationDecision;
use App\Models\AgencyVerification;
use App\Models\Application;
use App\Models\Document;
use App\Models\DocumentVerification;
use App\Models\User;
use App\Models\VerificationLog;
use App\Notifications\ApplicationStatusChanged;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class AgencyVerificationService
{
    public const STAGE_DUKCAPIL = 'dukcapil';

    public const STAGE_SOSIAL = 'sosial';

    public const STAGE_PENDIDIKAN = 'pendidikan';

    public const STAGE_BKPSDM = 'bkpsdm';

    public const STAGE_KESEHATAN = 'kesehatan';

    public const STAGE_PARSEPOR = 'parsepor';

    public const STAGE_KABUPATEN = 'kabupaten';

    /**
     * Dokumen yang langsung dianggap memenuhi syarat tanpa penilaian dinas.
     *
     * @var array<int, string>
     */
    public const AUTO_MEMENUHI_DOCUMENT_CODES = ['BUKU-REKENING-BPDK'];

    public function __construct(
        private readonly SelectionScoringService $scoring,
    ) {}

    public static function stageFor(User $user): string
    {
        return match ($user->role) {
            UserRole::OPERATOR_DUKCAPIL => self::STAGE_DUKCAPIL,
            UserRole::OPERATOR_SOSIAL => self::STAGE_SOSIAL,
            UserRole::OPERATOR_PENDIDIKAN => self::STAGE_PENDIDIKAN,
            UserRole::OPERATOR_BKPSDM => self::STAGE_BKPSDM,
            UserRole::OPERATOR_DINKES => self::STAGE_KESEHATAN,
            UserRole::OPERATOR_PARSEPOR => self::STAGE_PARSEPOR,
            UserRole::OPERATOR_KABUPATEN => self::STAGE_KABUPATEN,
            default => throw new \LogicException('Role tidak memiliki tahap penilaian dokumen.'),
        };
    }

    public static function stageLabel(string $stage): string
    {
        return match ($stage) {
            self::STAGE_DUKCAPIL => 'Dukcapil',
            self::STAGE_SOSIAL => 'Dinas Sosial',
            self::STAGE_PENDIDIKAN => 'Disdikbud',
            self::STAGE_BKPSDM => 'BKPSDM',
            self::STAGE_KESEHATAN => 'Dinkes',
            self::STAGE_PARSEPOR => 'Parsepor',
            self::STAGE_KABUPATEN => 'Operator Kabupaten',
            default => $stage,
        };
    }

    /**
     * Dinas yang wajib memutuskan sebuah application. Dukcapil, Disdikbud,
     * dan BKPSDM menilai semua jalur; Dinas Sosial hanya jalur Tidak Mampu,
     * Dinkes hanya Disabilitas, dan Parsepor hanya Prestasi.
     *
     * @return array<int, string> kode agency
     */
    public static function requiredAgencies(Application $application): array
    {
        $agencies = array_keys(config('kartu_hebat.agencies'));

        $excluded = collect(UserRole::cases())
            ->filter(fn (UserRole $role) => $role->isAgency() && $role->verifiedTrack() !== null)
            ->filter(fn (UserRole $role) => $role->verifiedTrack() !== $application->application_type)
            ->map(fn (UserRole $role) => $role->agencyCode())
            ->all();

        return array_values(array_diff($agencies, $excluded));
    }

    /**
     * Putaran penilaian aktif untuk aplikasi: dihitung dari jumlah submission
     * mahasiswa (log aksi "submitted") sehingga tiap pengiriman ulang setelah
     * perbaikan membuka putaran baru. Minimum 1.
     */
    public static function currentRound(Application $application): int
    {
        $round = $application->verificationLogs()
            ->where('action', 'submitted')
            ->count();

        return max(1, $round);
    }

    /**
     * Apakah operator kabupaten boleh menilai ulang pengajuan yang dibuka
     * kembali lewat sanggahan yang dikabulkan.
     */
    public static function canReassessSanggahan(Application $application, User $user): bool
    {
        if ($user->role !== UserRole::OPERATOR_KABUPATEN) {
            return false;
        }

        $application->loadMissing('sanggahan');

        return $application->status === ApplicationStatus::VERIFIKASI_DINAS
            && $application->hasGrantedSanggahan()
            && $application->isReopenedForVerification();
    }

    /**
     * Apakah verifikator masih boleh menilai dokumen pada tahapnya.
     */
    public static function canVerifyStage(Application $application, string $stage): bool
    {
        if ($application->status->value !== ApplicationStatus::VERIFIKASI_DINAS->value) {
            return false;
        }

        if ($stage === self::STAGE_KABUPATEN) {
            return $application->hasGrantedSanggahan()
                && $application->isReopenedForVerification();
        }

        return in_array($stage, self::requiredAgencies($application), true);
    }

    /**
     * Dokumen yang relevan untuk ditampilkan pada halaman verifikasi user.
     * Role non-dinas (kabupaten/desa/kecamatan) melihat semua dokumen.
     *
     * @return Collection<int, Document>
     */
    public static function documentsVisibleTo(Application $application, User $user): Collection
    {
        $application->loadMissing('documents.type');

        $codes = $user->role->visibleDocumentCodes();

        if ($codes === null) {
            return $application->documents;
        }

        return $application->documents
            ->filter(fn (Document $document): bool => in_array($document->type?->code, $codes, true))
            ->values();
    }

    /**
     * Dokumen yang menjadi tanggung jawab penilaian MS/TMS role tersebut.
     *
     * @return Collection<int, Document>
     */
    public static function documentsAssessableBy(Application $application, User $user): Collection
    {
        $application->loadMissing('documents.type');

        if ($user->role === UserRole::OPERATOR_KABUPATEN) {
            if (! self::canReassessSanggahan($application, $user)) {
                return collect();
            }

            return $application->documents
                ->reject(fn (Document $document): bool => in_array(
                    $document->type?->code,
                    self::AUTO_MEMENUHI_DOCUMENT_CODES,
                    true,
                ))
                ->values();
        }

        $codes = $user->role->assessableDocumentCodes();

        if ($codes === []) {
            return collect();
        }

        return $application->documents
            ->filter(fn (Document $document): bool => in_array($document->type?->code, $codes, true))
            ->values();
    }

    /**
     * Simpan hasil penilaian satu dokumen (autosave per klik).
     */
    public function assessDocument(
        Application $application,
        Document $document,
        User $verifier,
        DocumentVerificationResult $result,
        ?string $notes = null,
    ): DocumentVerification {
        $stage = self::stageFor($verifier);
        $this->assertCanVerifyStage($application, $stage);
        $this->assertDocumentAssessable($application, $document, $verifier);

        if (
            $result === DocumentVerificationResult::TIDAK_MEMENUHI
            && ($notes === null || trim($notes) === '')
        ) {
            throw ValidationException::withMessages([
                'notes' => 'Catatan wajib diisi saat dokumen ditandai tidak memenuhi syarat.',
            ]);
        }

        $round = self::currentRound($application);

        return DocumentVerification::query()->updateOrCreate(
            [
                'document_id' => $document->id,
                'stage' => $stage,
                'round' => $round,
            ],
            [
                'application_id' => $application->id,
                'verifier_id' => $verifier->id,
                'result' => $result,
                'notes' => $notes !== null && trim($notes) !== '' ? trim($notes) : null,
                'verified_at' => now(),
            ],
        );
    }

    /**
     * Batalkan penilaian dokumen tertentu.
     */
    public function cancelDocumentAssessment(
        Application $application,
        Document $document,
        User $verifier,
    ): void {
        $stage = self::stageFor($verifier);
        $this->assertCanVerifyStage($application, $stage);
        $this->assertDocumentAssessable($application, $document, $verifier);

        DocumentVerification::query()
            ->where('document_id', $document->id)
            ->where('stage', $stage)
            ->where('round', self::currentRound($application))
            ->delete();
    }

    public function resetForDocument(Document $document): void
    {
        DocumentVerification::query()
            ->where('document_id', $document->id)
            ->delete();
    }

    public function resetForApplication(Application $application): void
    {
        DocumentVerification::query()
            ->where('application_id', $application->id)
            ->delete();
    }

    /**
     * Dokumen pada putaran verifikasi berjalan yang dinilai tidak memenuhi
     * syarat oleh dinas, lengkap dengan catatan verifikatornya.
     *
     * @return Collection<int, DocumentVerification>
     */
    public function rejectedDocumentsFor(Application $application): Collection
    {
        return DocumentVerification::query()
            ->where('application_id', $application->id)
            ->where('round', self::currentRound($application))
            ->where('result', DocumentVerificationResult::TIDAK_MEMENUHI->value)
            ->with(['document.type', 'verifier'])
            ->orderBy('stage')
            ->get();
    }

    /**
     * Validasi bahwa seluruh berkas yang menjadi kewenangan dinas telah
     * dinilai sebelum dinas membuat keputusan MS / TMS. Dinas yang hanya
     * meninjau (Sosial, BKPSDM, Parsepor) tidak memiliki checklist wajib.
     */
    public function assertAllDocumentsVerified(
        Application $application,
        User $operator,
        VerificationDecision $decision,
    ): void {
        $stage = self::stageFor($operator);
        $round = self::currentRound($application);

        $documentIds = self::documentsAssessableBy($application, $operator)->pluck('id');

        if ($documentIds->isEmpty()) {
            return;
        }

        $verifiedDocumentIds = DocumentVerification::query()
            ->where('application_id', $application->id)
            ->where('stage', $stage)
            ->where('round', $round)
            ->pluck('document_id');

        $unverifiedIds = $documentIds->diff($verifiedDocumentIds);

        if ($unverifiedIds->isNotEmpty()) {
            $unverifiedNames = Document::query()
                ->whereIn('id', $unverifiedIds)
                ->with('type')
                ->get()
                ->pluck('type.name')
                ->implode(', ');

            throw ValidationException::withMessages([
                'document_verification' => "Semua dokumen harus dinilai terlebih dahulu sebelum mengajukan keputusan {$decision->label()}. Dokumen yang belum dinilai: {$unverifiedNames}.",
            ]);
        }
    }

    /**
     * Menerima dan memproses keputusan akhir verifikasi oleh dinas berwenang.
     * Mengelola pencatatan verifikasi dinas, pembaruan profil mahasiswa,
     * konsensus multi-dinas, transisi status aplikasi, dan notifikasi.
     */
    public function submitDecision(
        Application $application,
        User $operator,
        VerificationDecision $decision,
        ?string $notes = null,
        ?int $desil = null,
    ): Application {
        if ($operator->role === UserRole::OPERATOR_KABUPATEN) {
            return $this->submitSanggahanReassessment($application, $operator, $decision, $notes, $desil);
        }

        if (! $application->isVerificationWindowOpen()) {
            throw ValidationException::withMessages([
                'decision' => 'Pengajuan periode historis tidak dapat diverifikasi ulang.',
            ]);
        }

        if ($application->status !== ApplicationStatus::VERIFIKASI_DINAS) {
            throw ValidationException::withMessages(['decision' => 'Pengajuan tidak berada pada antrean verifikasi dinas.']);
        }

        if (! in_array($operator->role->agencyCode(), self::requiredAgencies($application), true)) {
            throw ValidationException::withMessages([
                'decision' => 'Dinas ini tidak berwenang menilai aplikasi jalur '.($application->application_type?->label() ?? 'ini').'.',
            ]);
        }

        if (in_array($decision, [VerificationDecision::MS, VerificationDecision::TMS], true)) {
            $this->assertAllDocumentsVerified($application, $operator, $decision);
        }

        return DB::transaction(function () use ($application, $operator, $decision, $notes, $desil): Application {
            $application = Application::query()
                ->lockForUpdate()
                ->findOrFail($application->getKey());

            if ($application->status !== ApplicationStatus::VERIFIKASI_DINAS) {
                throw ValidationException::withMessages([
                    'decision' => 'Pengajuan sudah diproses oleh verifikator lain.',
                ]);
            }

            $from = $application->status;
            $target = $this->storeVerificationAndResolveTarget(
                $application,
                $operator,
                $decision,
                $notes,
                $desil,
            );

            if ($target !== null && $target !== $from) {
                $application->update([
                    'status' => $target,
                    'catatan' => $decision === VerificationDecision::MS ? null : $notes,
                    'locked_at' => $target->isEditableByStudent() ? null : now(),
                ]);

                if ($target === ApplicationStatus::SELEKSI_KABUPATEN) {
                    $this->scoring->recalculateRanking(
                        $operator->kabupaten_id,
                        $application->periode,
                        applicationType: $application->application_type,
                    );
                }

                $this->log(
                    $application,
                    $from,
                    $target,
                    'verification_'.$decision->value,
                    $notes,
                    $operator,
                    ['role' => $operator->role->value],
                );

                $revealPending = $target === ApplicationStatus::TMS && $application->isTmsRevealPending();

                $this->notifyStudent(
                    $application,
                    'Status verifikasi diperbarui',
                    $revealPending
                        ? 'Hasil verifikasi pengajuan '.$application->nomor_pengajuan.' telah diproses dan akan diumumkan melalui Masa Sanggah.'
                        : $target->label().($notes ? ': '.$notes : '.'),
                );

                $this->notifyNextOperators($application, $target);
            } else {
                $this->log(
                    $application,
                    $from,
                    $from,
                    'agency_verification_'.$decision->value,
                    $notes,
                    $operator,
                    ['agency' => $operator->role->agencyCode()],
                );
            }

            return $application->fresh();
        });
    }

    /**
     * Penilaian ulang sanggahan oleh operator kabupaten. Keputusan ini
     * menggantikan keputusan dinas yang dianulir dan menjadi keputusan final
     * pertama yang tersimpan.
     */
    public function submitSanggahanReassessment(
        Application $application,
        User $operator,
        VerificationDecision $decision,
        ?string $notes = null,
        ?int $desil = null,
    ): Application {
        if (! self::canReassessSanggahan($application, $operator)) {
            throw ValidationException::withMessages([
                'decision' => 'Pengajuan ini tidak sedang menunggu penilaian ulang sanggahan.',
            ]);
        }

        if (in_array($decision, [VerificationDecision::MS, VerificationDecision::TMS], true)) {
            $this->assertAllDocumentsVerified($application, $operator, $decision);
        }

        if (
            $decision === VerificationDecision::MS
            && DocumentVerification::query()
                ->where('application_id', $application->id)
                ->where('stage', self::STAGE_KABUPATEN)
                ->where('round', self::currentRound($application))
                ->where('result', DocumentVerificationResult::TIDAK_MEMENUHI->value)
                ->exists()
        ) {
            throw ValidationException::withMessages([
                'decision' => 'Keputusan Memenuhi Syarat (MS) tidak dapat dipilih karena masih ada dokumen yang dinilai Tidak Memenuhi Syarat (TMS).',
            ]);
        }

        $notes = $notes !== null ? trim($notes) : null;

        if ($decision === VerificationDecision::TMS && ($notes === null || $notes === '')) {
            throw ValidationException::withMessages([
                'notes' => 'Catatan wajib diisi untuk keputusan Tidak Memenuhi Syarat (TMS).',
            ]);
        }

        if (
            $decision === VerificationDecision::MS
            && $application->application_type === ApplicationType::TIDAK_MAMPU
            && ($desil === null || $desil < 1 || $desil > 10)
        ) {
            throw ValidationException::withMessages([
                'desil' => 'Desil 1–10 wajib diisi untuk mengabulkan penilaian ulang jalur Tidak Mampu.',
            ]);
        }

        return DB::transaction(function () use ($application, $operator, $decision, $notes, $desil): Application {
            $application = Application::query()
                ->lockForUpdate()
                ->findOrFail($application->getKey());

            if (! self::canReassessSanggahan($application, $operator)) {
                throw ValidationException::withMessages([
                    'decision' => 'Pengajuan sudah diproses oleh verifikator lain.',
                ]);
            }

            $application->loadMissing(['mahasiswa.profile', 'pendaftaran.periode', 'verificationLogs']);

            $from = $application->status;
            $annulledAgencies = $this->annulledAgencies($application);
            $currentVerifications = $application->agencyVerifications()->get()->keyBy('agency');

            if ($decision === VerificationDecision::MS) {
                $this->applyReassessmentMs(
                    $application,
                    $operator,
                    $notes,
                    $desil,
                    $currentVerifications,
                );

                $application->unsetRelation('agencyVerifications');
                $this->scoring->calculate($application, $operator->id);

                $target = ApplicationStatus::SELEKSI_KABUPATEN;

                $application->update([
                    'status' => $target,
                    'catatan' => null,
                    'locked_at' => now(),
                ]);

                $this->scoring->recalculateRanking(
                    $operator->kabupaten_id,
                    $application->periode,
                    applicationType: $application->application_type,
                );

                $this->log(
                    $application,
                    $from,
                    $target,
                    'sanggahan_reassessment_MS',
                    $notes,
                    $operator,
                    [
                        'role' => $operator->role->value,
                        'annulled_agencies' => $annulledAgencies,
                        'reassessed_agencies' => self::requiredAgencies($application),
                        'desil' => $desil,
                    ],
                );

                $this->notifyStudent(
                    $application,
                    'Penilaian ulang sanggahan selesai',
                    'Sanggahan Anda dikabulkan. Pengajuan '.$application->nomor_pengajuan.' masuk tahap '.$target->label().'.',
                );

                $this->notifyNextOperators($application, $target);

                return $application->fresh();
            }

            $agenciesToMark = $annulledAgencies !== []
                ? $annulledAgencies
                : self::requiredAgencies($application);

            foreach ($agenciesToMark as $agency) {
                $this->storeReassessmentVerification(
                    $application,
                    $agency,
                    $operator,
                    VerificationDecision::TMS,
                    $notes,
                    null,
                    $currentVerifications->get($agency),
                );

                $this->applyReassessmentProfileMutation(
                    $application,
                    $agency,
                    VerificationDecision::TMS,
                    null,
                );
            }

            $target = ApplicationStatus::TMS;

            $application->update([
                'status' => $target,
                'catatan' => $notes,
                'locked_at' => now(),
            ]);

            $this->log(
                $application,
                $from,
                $target,
                'sanggahan_reassessment_TMS',
                $notes,
                $operator,
                [
                    'role' => $operator->role->value,
                    'annulled_agencies' => $annulledAgencies,
                    'reassessed_agencies' => $agenciesToMark,
                ],
            );

            $this->notifyStudent(
                $application,
                'Penilaian ulang sanggahan selesai',
                $application->isTmsRevealPending()
                    ? 'Hasil penilaian ulang sanggahan pengajuan '.$application->nomor_pengajuan.' telah diproses dan akan diumumkan melalui Masa Sanggah.'
                    : 'Penilaian ulang sanggahan pengajuan '.$application->nomor_pengajuan.' tetap menyatakan Tidak Memenuhi Syarat (TMS).',
            );

            return $application->fresh();
        });
    }

    /**
     * @param  Collection<string, AgencyVerification>  $currentVerifications
     */
    private function applyReassessmentMs(
        Application $application,
        User $operator,
        ?string $notes,
        ?int $desil,
        Collection $currentVerifications,
    ): void {
        foreach (self::requiredAgencies($application) as $agency) {
            $existing = $currentVerifications->get($agency);

            if ($existing?->decision === VerificationDecision::MS && $agency !== self::STAGE_SOSIAL) {
                continue;
            }

            $this->storeReassessmentVerification(
                $application,
                $agency,
                $operator,
                VerificationDecision::MS,
                $notes,
                $desil,
                $existing,
            );

            $this->applyReassessmentProfileMutation($application, $agency, VerificationDecision::MS, $desil);
        }
    }

    private function storeReassessmentVerification(
        Application $application,
        string $agency,
        User $operator,
        VerificationDecision $decision,
        ?string $notes,
        ?int $desil,
        ?AgencyVerification $existing = null,
    ): AgencyVerification {
        $metadata = [
            'source' => 'sanggahan_reassessment',
            'reassessed_by' => $operator->id,
            'reassessed_by_role' => $operator->role->value,
        ];

        if ($agency === self::STAGE_SOSIAL && $desil !== null) {
            $metadata['desil'] = $desil;
        }

        if ($existing !== null) {
            $metadata['original_decision'] = $existing->decision->value;
            $metadata['original_verifier_id'] = $existing->verifier_id;
            $metadata['original_notes'] = $existing->notes;
        }

        return AgencyVerification::query()->updateOrCreate(
            [
                'application_id' => $application->id,
                'agency' => $agency,
            ],
            [
                'verifier_id' => $operator->id,
                'decision' => $decision,
                'notes' => $notes,
                'metadata' => $metadata,
                'verified_at' => now(),
            ],
        );
    }

    private function applyReassessmentProfileMutation(
        Application $application,
        string $agency,
        VerificationDecision $decision,
        ?int $desil,
    ): void {
        $profile = $application->mahasiswa?->profile;

        if (! $profile) {
            return;
        }

        if ($agency === self::STAGE_DUKCAPIL) {
            $profile->update([
                'status_kependudukan' => $decision === VerificationDecision::MS ? 'sesuai' : 'tidak_sesuai',
            ]);
        }

        if ($agency === self::STAGE_SOSIAL) {
            $profile->update([
                'desil_sosial' => $decision === VerificationDecision::MS ? $desil : null,
            ]);
        }
    }

    /**
     * @return array<int, string>
     */
    private function annulledAgencies(Application $application): array
    {
        $log = $application->verificationLogs()
            ->where('action', 'sanggahan_granted')
            ->latest('id')
            ->first();

        return array_values(array_unique($log?->metadata['annulled_agencies'] ?? []));
    }

    private function storeVerificationAndResolveTarget(
        Application $application,
        User $operator,
        VerificationDecision $decision,
        ?string $notes,
        ?int $desil,
    ): ?ApplicationStatus {
        if (
            $decision !== VerificationDecision::MS
            || $operator->role !== UserRole::OPERATOR_SOSIAL
        ) {
            $desil = null;
        }

        AgencyVerification::query()->updateOrCreate(
            [
                'application_id' => $application->id,
                'agency' => $operator->role->agencyCode(),
            ],
            [
                'verifier_id' => $operator->id,
                'decision' => $decision,
                'notes' => $notes,
                'metadata' => array_filter(['desil' => $desil], fn ($value) => $value !== null),
                'verified_at' => now(),
            ],
        );

        $profile = $application->mahasiswa()->with('profile')->firstOrFail()->profile;

        if ($profile) {
            match ($operator->role) {
                UserRole::OPERATOR_DUKCAPIL => $profile->update([
                    'status_kependudukan' => match ($decision) {
                        VerificationDecision::MS => 'sesuai',
                        VerificationDecision::TMS => 'tidak_sesuai',
                    },
                ]),
                UserRole::OPERATOR_SOSIAL => $profile->update([
                    'desil_sosial' => $desil,
                ]),
                default => null,
            };
        }

        $requiredAgencies = self::requiredAgencies($application);
        $verifications = $application->agencyVerifications()
            ->whereIn('agency', $requiredAgencies)
            ->get();

        if ($verifications->count() < count($requiredAgencies)) {
            return null;
        }

        if ($verifications->contains(fn ($verification) => $verification->decision === VerificationDecision::TMS)) {
            return ApplicationStatus::TMS;
        }

        $this->scoring->calculate($application, $operator->id);

        return ApplicationStatus::SELEKSI_KABUPATEN;
    }

    private function assertCanVerifyStage(Application $application, string $stage): void
    {
        if (! self::canVerifyStage($application, $stage)) {
            throw ValidationException::withMessages([
                'document_verification' => 'Penilaian dokumen hanya dapat diubah saat aplikasi berada pada tahap penilaian ini.',
            ]);
        }
    }

    private function assertDocumentAssessable(
        Application $application,
        Document $document,
        User $verifier,
    ): void {
        $assessableIds = self::documentsAssessableBy($application, $verifier)->pluck('id');

        if (! in_array($document->id, $assessableIds->all(), true)) {
            throw ValidationException::withMessages([
                'document_verification' => 'Dokumen ini bukan kewenangan penilaian instansi Anda.',
            ]);
        }
    }

    private function notifyStudent(Application $application, string $title, string $message): void
    {
        $application->mahasiswa->notify(new ApplicationStatusChanged(
            $application,
            $title,
            $message,
            $application->pendaftaran_id
                ? route('mahasiswa.dashboard', absolute: false)
                : route('student.history', absolute: false),
        ));
    }

    private function notifyNextOperators(Application $application, ApplicationStatus $status): void
    {
        $application->loadMissing('mahasiswa.profile.village');

        $query = User::query()->where('status', 'active');
        $title = 'Pengajuan siap diverifikasi';
        $message = $application->nomor_pengajuan.' siap diproses.';

        match ($status) {
            ApplicationStatus::VERIFIKASI_DINAS => $query
                ->whereIn('role', collect(UserRole::cases())
                    ->filter(fn (UserRole $role) => $role->isAgency())
                    ->filter(fn (UserRole $role) => in_array(
                        $role->agencyCode(),
                        self::requiredAgencies($application),
                        true,
                    ))
                    ->pluck('value')
                    ->all())
                ->where('kabupaten_id', $application->mahasiswa->profile->village->kabupaten_id),
            ApplicationStatus::SELEKSI_KABUPATEN => $query
                ->where('role', UserRole::OPERATOR_KABUPATEN->value)
                ->where('kabupaten_id', $application->mahasiswa->profile->village->kabupaten_id),
            default => $query->whereRaw('1 = 0'),
        };

        $query->get()->each(function (User $operator) use ($application, $title, $message): void {
            $operator->notify(new ApplicationStatusChanged(
                $application,
                $title,
                $message,
                route('operator.applications.show', $application, absolute: false),
            ));
        });
    }

    /**
     * @param  array<string, mixed>  $metadata
     */
    private function log(
        Application $application,
        ?ApplicationStatus $from,
        ApplicationStatus $to,
        string $action,
        ?string $notes,
        ?User $actor = null,
        array $metadata = [],
    ): VerificationLog {
        return VerificationLog::query()->create([
            'application_id' => $application->id,
            'actor_id' => $actor?->id,
            'from_status' => $from?->value,
            'to_status' => $to->value,
            'action' => $action,
            'notes' => $notes,
            'metadata' => $metadata !== [] ? $metadata : null,
        ]);
    }
}
