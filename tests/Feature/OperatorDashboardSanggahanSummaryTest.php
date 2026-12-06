<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Enums\SanggahanStatus;
use App\Enums\UserRole;
use App\Models\Application;
use App\Models\Kabupaten;
use App\Models\Kecamatan;
use App\Models\MahasiswaProfile;
use App\Models\Periode;
use App\Models\Sanggahan;
use App\Models\User;
use App\Models\Village;
use Database\Seeders\RegionSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class OperatorDashboardSanggahanSummaryTest extends TestCase
{
    use RefreshDatabase;

    private Periode $periode;

    private Village $village;

    private User $operator;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RegionSeeder::class);

        $this->village = Village::query()->firstOrFail();

        $this->periode = Periode::query()->create([
            'tahun' => 2026,
            'nama' => config('kartu_hebat.current_period'),
            'tanggal_mulai' => '2026-07-01',
            'tanggal_selesai' => '2026-12-31',
            'tanggal_mulai_sanggah' => '2026-11-10',
            'tanggal_selesai_sanggah' => '2026-12-10',
            'status' => 'aktif',
        ]);

        $this->operator = User::factory()->create([
            'role' => UserRole::OPERATOR_KABUPATEN,
            'kabupaten_id' => $this->village->kabupaten_id,
        ]);
        $this->operator->forceFill(['two_factor_confirmed_at' => now()])->save();
    }

    public function test_kabupaten_operator_sees_tms_and_sanggahan_summary_per_track(): void
    {
        $this->application(ApplicationType::AKADEMIK, ApplicationStatus::TMS);
        $this->sanggahan($this->application(ApplicationType::AKADEMIK, ApplicationStatus::TMS), SanggahanStatus::DIAJUKAN);
        $this->sanggahan($this->application(ApplicationType::AKADEMIK, ApplicationStatus::SELEKSI_KABUPATEN), SanggahanStatus::DIKABULKAN);
        $this->sanggahan($this->application(ApplicationType::AKADEMIK, ApplicationStatus::TMS), SanggahanStatus::DITOLAK);

        $this->sanggahan($this->application(ApplicationType::NON_AKADEMIK, ApplicationStatus::DITERIMA), SanggahanStatus::DIKABULKAN);

        $response = $this->actingAs($this->operator)->get(route('operator.dashboard'));

        $response->assertOk();
        $response->assertSee('Rekap TMS &amp; Sanggahan per Jalur', false);
        $response->assertSee('Total TMS Awal');
        $response->assertSee('Sudah Sanggah');
        $response->assertSee('Belum Sanggah');

        $summary = $response->viewData('sanggahanSummary')->keyBy('category');

        $this->assertSame([
            'category' => 'AKADEMIK',
            'label' => ApplicationType::AKADEMIK->label(),
            'total' => 4,
            'submitted' => 3,
            'awaiting' => 1,
            'granted' => 1,
            'rejected' => 1,
            'not_submitted' => 1,
        ], $summary['AKADEMIK']);

        $this->assertSame(1, $summary['NON_AKADEMIK']['total']);
        $this->assertSame(1, $summary['NON_AKADEMIK']['granted']);
        $this->assertSame(0, $summary['TIDAK_MAMPU']['total']);
        $this->assertSame(0, $summary['DISABILITAS']['total']);

        $this->assertSame(5, $summary['TOTAL']['total']);
        $this->assertSame(4, $summary['TOTAL']['submitted']);
        $this->assertSame(1, $summary['TOTAL']['awaiting']);
        $this->assertSame(2, $summary['TOTAL']['granted']);
        $this->assertSame(1, $summary['TOTAL']['rejected']);
        $this->assertSame(1, $summary['TOTAL']['not_submitted']);
    }

    public function test_summary_excludes_non_tms_without_sanggahan_other_periods_and_other_kabupaten(): void
    {
        $this->application(ApplicationType::AKADEMIK, ApplicationStatus::TMS);

        $this->application(ApplicationType::AKADEMIK, ApplicationStatus::SELEKSI_KABUPATEN);
        $this->application(ApplicationType::AKADEMIK, ApplicationStatus::DITERIMA);
        $this->application(ApplicationType::AKADEMIK, ApplicationStatus::DRAFT);
        $this->application(ApplicationType::AKADEMIK, ApplicationStatus::TMS, periode: '2025/2026 Ganjil');

        $otherStudent = $this->student($this->otherKabupatenVillage());
        $this->application(ApplicationType::AKADEMIK, ApplicationStatus::TMS, student: $otherStudent);

        $summary = $this->actingAs($this->operator)
            ->get(route('operator.dashboard'))
            ->viewData('sanggahanSummary')
            ->keyBy('category');

        $this->assertSame(1, $summary['AKADEMIK']['total']);
        $this->assertSame(1, $summary['AKADEMIK']['not_submitted']);
        $this->assertSame(1, $summary['TOTAL']['total']);
    }

    public function test_agency_operator_does_not_see_sanggahan_summary(): void
    {
        $dukcapil = User::factory()->create([
            'role' => UserRole::OPERATOR_DUKCAPIL,
            'kabupaten_id' => $this->village->kabupaten_id,
        ]);
        $dukcapil->forceFill(['two_factor_confirmed_at' => now()])->save();

        $this->application(ApplicationType::AKADEMIK, ApplicationStatus::TMS);

        $this->actingAs($dukcapil)
            ->get(route('operator.dashboard'))
            ->assertOk()
            ->assertDontSee('Rekap TMS &amp; Sanggahan per Jalur', false);
    }

    private function application(
        ApplicationType $type,
        ApplicationStatus $status,
        ?string $periode = null,
        ?User $student = null,
    ): Application {
        $student ??= $this->student($this->village);

        return Application::query()->create([
            'nomor_pengajuan' => 'KHM-SG-'.fake()->unique()->numerify('######'),
            'mahasiswa_id' => $student->id,
            'periode' => $periode ?? config('kartu_hebat.current_period'),
            'application_type' => $type,
            'status' => $status,
            'submitted_at' => $status === ApplicationStatus::DRAFT ? null : now(),
            'locked_at' => $status === ApplicationStatus::DRAFT ? null : now(),
        ]);
    }

    private function sanggahan(Application $application, SanggahanStatus $status): Sanggahan
    {
        return Sanggahan::query()->create([
            'application_id' => $application->id,
            'periode_id' => $this->periode->id,
            'submitted_by' => $application->mahasiswa_id,
            'status' => $status,
            'uraian' => 'Sanggahan pengujian untuk ringkasan dashboard.',
            'catatan_keputusan' => $status->isDecided() ? 'Keputusan pengujian.' : null,
            'decided_at' => $status->isDecided() ? now() : null,
        ]);
    }

    private function student(Village $village): User
    {
        $student = User::factory()->create([
            'role' => UserRole::MAHASISWA,
            'village_id' => $village->id,
            'kecamatan_id' => $village->kecamatan_id,
            'kabupaten_id' => $village->kabupaten_id,
        ]);

        MahasiswaProfile::query()->create([
            'user_id' => $student->id,
            'nik' => fake()->unique()->numerify('6212############'),
            'nim' => fake()->unique()->numerify('KHM#######'),
            'phone' => '081200000000',
            'universitas' => 'Universitas Uji',
            'program_studi' => 'Teknik Informatika',
            'semester' => 5,
            'ipk' => 3.50,
            'alamat' => 'Alamat pengujian',
            'village_id' => $village->id,
            'penghasilan_keluarga' => 2500000,
            'jumlah_tanggungan' => 4,
        ]);

        return $student;
    }

    private function otherKabupatenVillage(): Village
    {
        $kabupaten = Kabupaten::query()->create([
            'code' => '9999',
            'name' => 'Kabupaten Lain',
        ]);

        $kecamatan = Kecamatan::query()->create([
            'kabupaten_id' => $kabupaten->id,
            'code' => '999901',
            'name' => 'Kecamatan Lain',
        ]);

        return Village::query()->create([
            'kabupaten_id' => $kabupaten->id,
            'kecamatan_id' => $kecamatan->id,
            'code' => '9999010001',
            'name' => 'Desa Lain',
            'type' => 'desa',
        ]);
    }
}
