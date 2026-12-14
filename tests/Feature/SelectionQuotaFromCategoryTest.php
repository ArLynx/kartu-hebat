<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Enums\UserRole;
use App\Exports\CandidatesExport;
use App\Models\Application;
use App\Models\JalurBeasiswa;
use App\Models\KategoriBeasiswa;
use App\Models\MahasiswaProfile;
use App\Models\Pendaftaran;
use App\Models\Periode;
use App\Models\Selection;
use App\Models\User;
use App\Models\Village;
use App\Services\SelectionQuotaResolver;
use Database\Seeders\JalurBeasiswaSeeder;
use Database\Seeders\RegionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SelectionQuotaFromCategoryTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RegionSeeder::class);
        $this->seed(JalurBeasiswaSeeder::class);
        Storage::fake('public');
        Notification::fake();
    }

    public function test_category_quota_overrides_configuration_quota(): void
    {
        config(['kartu_hebat.quotas.AKADEMIK' => 1]);

        $periode = $this->periode();
        $this->category($periode, ApplicationType::AKADEMIK, 2);
        $operator = $this->kabupatenOperator();

        $first = $this->candidate($operator, ApplicationType::AKADEMIK, 3.90);
        $second = $this->candidate($operator, ApplicationType::AKADEMIK, 3.80);

        $this->publish($operator);

        $this->assertSame(ApplicationStatus::DITERIMA, $first->fresh()->status);
        $this->assertSame(ApplicationStatus::DITERIMA, $second->fresh()->status);
    }

    public function test_configuration_quota_is_used_when_the_period_has_no_category(): void
    {
        config(['kartu_hebat.quotas.AKADEMIK' => 1]);

        $operator = $this->kabupatenOperator();
        $first = $this->candidate($operator, ApplicationType::AKADEMIK, 3.90);
        $second = $this->candidate($operator, ApplicationType::AKADEMIK, 3.80);

        $this->publish($operator);

        $this->assertSame(ApplicationStatus::DITERIMA, $first->fresh()->status);
        $this->assertSame(ApplicationStatus::DITOLAK, $second->fresh()->status);
    }

    public function test_category_quota_sums_categories_with_the_same_application_type(): void
    {
        $periode = $this->periode();
        $this->category($periode, ApplicationType::AKADEMIK, 1);
        $this->category($periode, ApplicationType::AKADEMIK, 1);
        $operator = $this->kabupatenOperator();

        $first = $this->candidate($operator, ApplicationType::AKADEMIK, 3.90);
        $second = $this->candidate($operator, ApplicationType::AKADEMIK, 3.80);

        $this->publish($operator);

        $this->assertSame(ApplicationStatus::DITERIMA, $first->fresh()->status);
        $this->assertSame(ApplicationStatus::DITERIMA, $second->fresh()->status);
    }

    public function test_quota_is_resolved_per_period_with_configuration_fallback(): void
    {
        config(['kartu_hebat.quotas.AKADEMIK' => 7]);

        $firstPeriod = $this->periode('Periode Kuota Pertama');
        $secondPeriod = $this->periode('Periode Kuota Kedua');

        $this->category($firstPeriod, ApplicationType::AKADEMIK, 2);
        $this->category($secondPeriod, ApplicationType::AKADEMIK, 5);

        $this->assertSame(2, app(SelectionQuotaResolver::class)->forType(ApplicationType::AKADEMIK, $firstPeriod->nama));
        $this->assertSame(5, app(SelectionQuotaResolver::class)->forType(ApplicationType::AKADEMIK, $secondPeriod->nama));
        $this->assertSame(7, app(SelectionQuotaResolver::class)->forType(ApplicationType::AKADEMIK, 'Periode Tanpa Kategori'));
    }

    public function test_publication_accepts_the_best_candidates_across_jalur_within_the_quota(): void
    {
        $periode = $this->periode();
        $kategori = $this->category($periode, ApplicationType::AKADEMIK, 1);
        $operator = $this->kabupatenOperator();

        $reguler = JalurBeasiswa::query()->where('kode', 'REGULER')->firstOrFail();
        $nonReguler = JalurBeasiswa::query()->where('kode', 'NON_REGULER')->firstOrFail();

        $best = $this->candidate($operator, ApplicationType::AKADEMIK, 3.95, $periode, $reguler, $kategori);
        $other = $this->candidate($operator, ApplicationType::AKADEMIK, 3.10, $periode, $nonReguler, $kategori);

        $this->publish($operator);

        $this->assertSame(ApplicationStatus::DITERIMA, $best->fresh()->status);
        $this->assertSame(ApplicationStatus::DITOLAK, $other->fresh()->status);
    }

    public function test_manual_decision_cannot_exceed_the_category_quota(): void
    {
        $periode = $this->periode();
        $this->category($periode, ApplicationType::AKADEMIK, 1);
        $operator = $this->kabupatenOperator();

        $first = $this->candidate($operator, ApplicationType::AKADEMIK, 3.90);
        $second = $this->candidate($operator, ApplicationType::AKADEMIK, 3.80);

        $this->actingAs($operator)
            ->post(route('operator.selection.store', $first), ['decision' => 'DITERIMA'])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->actingAs($operator)
            ->post(route('operator.selection.store', $second), ['decision' => 'DITERIMA'])
            ->assertRedirect()
            ->assertSessionHasErrors('decision');

        $this->assertNull($second->fresh()->selection->manual_decision);
    }

    public function test_import_cannot_exceed_the_category_quota_across_multiple_files(): void
    {
        $periode = $this->periode();
        $this->category($periode, ApplicationType::AKADEMIK, 2);
        $operator = $this->kabupatenOperator();

        $first = $this->candidate($operator, ApplicationType::AKADEMIK, 3.90);
        $second = $this->candidate($operator, ApplicationType::AKADEMIK, 3.80);
        $third = $this->candidate($operator, ApplicationType::AKADEMIK, 3.70);
        $fourth = $this->candidate($operator, ApplicationType::AKADEMIK, 3.60);

        $this->import($operator, [$first, $second])->assertSessionHas('success');

        $this->import($operator, [$third, $fourth])->assertSessionHasErrors('excel_file');

        $this->assertNull($third->fresh()->selection->manual_decision);
        $this->assertNull($fourth->fresh()->selection->manual_decision);
    }

    public function test_export_uses_the_same_cross_jalur_quota_as_publication(): void
    {
        $periode = $this->periode();
        $kategori = $this->category($periode, ApplicationType::AKADEMIK, 1);
        $operator = $this->kabupatenOperator();

        $reguler = JalurBeasiswa::query()->where('kode', 'REGULER')->firstOrFail();
        $nonReguler = JalurBeasiswa::query()->where('kode', 'NON_REGULER')->firstOrFail();

        $best = $this->candidate($operator, ApplicationType::AKADEMIK, 3.95, $periode, $reguler, $kategori);
        $other = $this->candidate($operator, ApplicationType::AKADEMIK, 3.10, $periode, $nonReguler, $kategori);

        $export = new CandidatesExport((int) $operator->kabupaten_id, ApplicationType::AKADEMIK);
        $decisionIndex = array_search('Keputusan', $export->headings(), true);

        $decisions = $export->collection()->mapWithKeys(
            fn (Application $application): array => [$application->id => $export->map($application)[$decisionIndex]],
        );

        $this->assertSame(ApplicationStatus::DITERIMA->value, $decisions[$best->id]);
        $this->assertSame(ApplicationStatus::DITOLAK->value, $decisions[$other->id]);
    }

    private function publish(User $operator): void
    {
        $this->actingAs($operator)
            ->post(route('operator.selection.publish'), [
                'sk_file' => UploadedFile::fake()->create('sk-penetapan.pdf', 200, 'application/pdf'),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');
    }

    /**
     * @param  array<int, Application>  $applications
     */
    private function import(User $operator, array $applications): TestResponse
    {
        $rows = collect($applications)
            ->map(fn (Application $application): string => "{$application->nomor_pengajuan},DITERIMA,")
            ->implode("\n");

        $file = UploadedFile::fake()->createWithContent(
            'acc-pimpinan.csv',
            "nomor_pengajuan,keputusan,catatan_internal\n{$rows}\n",
        );

        return $this->actingAs($operator)
            ->post(route('operator.selection.import'), ['excel_file' => $file]);
    }

    private function kabupatenOperator(): User
    {
        $village = Village::query()->with('kecamatan')->firstOrFail();

        $operator = User::factory()->create([
            'role' => UserRole::OPERATOR_KABUPATEN,
            'kabupaten_id' => $village->kabupaten_id,
        ]);
        $operator->forceFill(['two_factor_confirmed_at' => now()])->save();

        return $operator;
    }

    private function periode(?string $nama = null): Periode
    {
        return Periode::query()->create([
            'tahun' => 2026,
            'nama' => $nama ?? (string) config('kartu_hebat.current_period'),
            'tanggal_mulai' => now()->subDay(),
            'tanggal_selesai' => now()->addDays(30),
            'status' => 'aktif',
        ]);
    }

    private function category(Periode $periode, ApplicationType $type, int $kuota): KategoriBeasiswa
    {
        return KategoriBeasiswa::query()->create([
            'periode_id' => $periode->id,
            'kode' => 'KAT-'.$type->value.'-'.Str::upper(Str::random(6)),
            'application_type' => $type,
            'nama' => $type->label(),
            'kuota' => $kuota,
            'aktif' => true,
            'urutan' => 1,
        ]);
    }

    private function candidate(
        User $operator,
        ApplicationType $type,
        float $ipk,
        ?Periode $periode = null,
        ?JalurBeasiswa $jalur = null,
        ?KategoriBeasiswa $kategori = null,
    ): Application {
        $periode ??= $this->periode();
        $village = Village::query()->where('kabupaten_id', $operator->kabupaten_id)->firstOrFail();
        $student = User::factory()->create(['role' => UserRole::MAHASISWA]);

        MahasiswaProfile::query()->create([
            'user_id' => $student->id,
            'village_id' => $village->id,
            'nik' => '6212'.str_pad((string) $student->id, 12, '0', STR_PAD_LEFT),
            'nim' => 'KHM-Q-'.str_pad((string) $student->id, 5, '0', STR_PAD_LEFT),
            'universitas' => 'Universitas Kuota',
            'program_studi' => 'Teknik Informatika',
            'semester' => 5,
            'ipk' => $ipk,
            'alamat' => 'Jalan Kuota',
        ]);

        $pendaftaran = null;

        if ($jalur && $kategori) {
            $pendaftaran = Pendaftaran::query()->create([
                'user_id' => $student->id,
                'periode_id' => $periode->id,
                'kategori_beasiswa_id' => $kategori->id,
                'jalur_beasiswa_id' => $jalur->id,
                'nomor_pendaftaran' => 'REG-Q-'.str_pad((string) $student->id, 6, '0', STR_PAD_LEFT),
                'status' => 'submitted',
            ]);
        }

        $application = Application::query()->create([
            'mahasiswa_id' => $student->id,
            'pendaftaran_id' => $pendaftaran?->id,
            'nomor_pengajuan' => 'KHM-Q-'.str_pad((string) $student->id, 6, '0', STR_PAD_LEFT),
            'periode' => $periode->nama,
            'status' => ApplicationStatus::SELEKSI_KABUPATEN,
            'application_type' => $type,
            'submitted_at' => now(),
        ]);

        Selection::query()->create([
            'application_id' => $application->id,
            'final_score' => 80.0,
            'rank' => 1,
        ]);

        return $application;
    }
}
