<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Enums\UserRole;
use App\Models\Application;
use App\Models\MahasiswaProfile;
use App\Models\Selection;
use App\Models\User;
use App\Models\Village;
use Database\Seeders\RegionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperatorSelectionStatusFilterTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RegionSeeder::class);
    }

    public function test_status_filter_matches_the_status_column_shown_in_the_table(): void
    {
        $operator = $this->kabupatenOperator();

        $waiting = $this->candidate($operator);
        $internalAccepted = $this->candidate($operator, manualDecision: 'diterima');
        $internalRejected = $this->candidate($operator, manualDecision: 'DITOLAK');
        $publishedAccepted = $this->candidate($operator, status: ApplicationStatus::DITERIMA, manualDecision: 'DITERIMA', published: true);
        $publishedRejected = $this->candidate($operator, status: ApplicationStatus::DITOLAK, manualDecision: 'DITOLAK', published: true);

        $this->assertFilteredCandidates($operator, 'menunggu', [$waiting]);
        $this->assertFilteredCandidates($operator, 'internal_diterima', [$internalAccepted]);
        $this->assertFilteredCandidates($operator, 'internal_ditolak', [$internalRejected]);
        $this->assertFilteredCandidates($operator, 'diterima', [$publishedAccepted]);
        $this->assertFilteredCandidates($operator, 'ditolak', [$publishedRejected]);
        $this->assertFilteredCandidates($operator, '', [$waiting, $internalAccepted, $internalRejected, $publishedAccepted, $publishedRejected]);
    }

    public function test_unknown_status_filter_falls_back_to_all_statuses(): void
    {
        $operator = $this->kabupatenOperator();
        $candidate = $this->candidate($operator);

        $this->assertFilteredCandidates($operator, 'tidak-dikenal', [$candidate]);
    }

    /**
     * @param  array<int, Application>  $expected
     */
    private function assertFilteredCandidates(User $operator, string $statusFilter, array $expected): void
    {
        $response = $this->actingAs($operator)->get(route('operator.selection', array_filter([
            'tab' => 'lolos',
            'application_type' => ApplicationType::AKADEMIK->value,
            'status_filter' => $statusFilter,
        ])))->assertOk();

        $visibleApplications = $response->viewData('applications')->pluck('id')->all();
        $expectedIds = collect($expected)->pluck('id')->all();

        sort($visibleApplications);
        sort($expectedIds);

        $this->assertSame($expectedIds, $visibleApplications, "Filter status '{$statusFilter}' tidak sesuai dengan kolom Status.");
    }

    private function kabupatenOperator(): User
    {
        $village = Village::query()->firstOrFail();

        $operator = User::factory()->create([
            'role' => UserRole::OPERATOR_KABUPATEN,
            'kabupaten_id' => $village->kabupaten_id,
        ]);
        $operator->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $operator;
    }

    private function candidate(
        User $operator,
        ?string $manualDecision = null,
        ApplicationStatus $status = ApplicationStatus::SELEKSI_KABUPATEN,
        bool $published = false,
    ): Application {
        $village = Village::query()->where('kabupaten_id', $operator->kabupaten_id)->firstOrFail();
        $student = User::factory()->create(['role' => UserRole::MAHASISWA]);
        MahasiswaProfile::query()->create([
            'user_id' => $student->id,
            'village_id' => $village->id,
            'nik' => '6212123456789'.str_pad((string) $student->id, 3, '0', STR_PAD_LEFT),
            'nim' => 'KHM-FLT-'.str_pad((string) $student->id, 4, '0', STR_PAD_LEFT),
            'universitas' => 'Universitas Pengujian',
            'program_studi' => 'Teknik Informatika',
            'semester' => 5,
            'ipk' => 3.75,
            'alamat' => 'Jalan Pengujian',
        ]);

        $application = Application::query()->create([
            'mahasiswa_id' => $student->id,
            'nomor_pengajuan' => 'KHM-2026-'.str_pad((string) $student->id, 6, '0', STR_PAD_LEFT),
            'periode' => config('kartu_hebat.current_period'),
            'status' => $status,
            'application_type' => ApplicationType::AKADEMIK,
        ]);

        Selection::query()->create([
            'application_id' => $application->id,
            'final_score' => 80.0,
            'manual_decision' => $manualDecision,
            'published_at' => $published ? now() : null,
        ]);

        return $application;
    }
}
