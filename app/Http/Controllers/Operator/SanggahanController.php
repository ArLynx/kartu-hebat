<?php

namespace App\Http\Controllers\Operator;

use App\Enums\ApplicationType;
use App\Enums\DocumentVerificationResult;
use App\Enums\SanggahanHasilPenilaian;
use App\Enums\SanggahanStatus;
use App\Exports\SanggahanExport;
use App\Http\Controllers\Controller;
use App\Http\Requests\SanggahanDecisionRequest;
use App\Models\Periode;
use App\Models\Sanggahan;
use App\Services\AgencyVerificationService;
use App\Services\SanggahanService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;
use Maatwebsite\Excel\Facades\Excel;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class SanggahanController extends Controller
{
    public function index(Request $request): View
    {
        $user = $request->user();

        $summary = Sanggahan::query()
            ->filteredQueue($user, $request->only(['periode_id', 'q']))
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status')
            ->mapWithKeys(fn ($total, $status): array => [(string) $status => (int) $total])
            ->all();

        $sanggahans = Sanggahan::query()
            ->filteredQueue($user, $request->only([
                'periode_id',
                'application_type',
                'status',
                'hasil',
                'q',
            ]))
            ->with([
                'application.mahasiswa.profile.village.kecamatan',
                'application.pendaftaran.jalurBeasiswa',
                'periode',
                'decidedBy',
            ])
            ->latest('id')
            ->paginate(15)
            ->withQueryString();

        return view('operator.sanggahan.index', [
            'sanggahans' => $sanggahans,
            'summary' => array_merge(
                array_fill_keys(array_map(fn (SanggahanStatus $status) => $status->value, SanggahanStatus::cases()), 0),
                $summary,
            ),
            'statuses' => SanggahanStatus::cases(),
            'hasilOptions' => SanggahanHasilPenilaian::cases(),
            'applicationTypes' => ApplicationType::cases(),
            'periodes' => Periode::query()
                ->orderByDesc('tahun')
                ->orderByDesc('tanggal_mulai')
                ->get(),
        ]);
    }

    public function export(Request $request): BinaryFileResponse
    {
        $filters = $request->boolean('all')
            ? []
            : $request->only([
                'periode_id',
                'application_type',
                'status',
                'hasil',
                'q',
            ]);

        $export = new SanggahanExport($request->user(), $filters);

        return Excel::download($export, $export->filename());
    }

    public function show(Request $request, Sanggahan $sanggahan): View
    {
        $sanggahan->loadMissing('application');

        $this->authorize('view', $sanggahan->application);

        $currentRound = AgencyVerificationService::currentRound($sanggahan->application);

        $sanggahan->load([
            'application.mahasiswa.profile.village.kecamatan',
            'application.pendaftaran.jalurBeasiswa',
            'application.agencyVerifications',
            'application.documentVerifications' => fn ($query) => $query
                ->where('round', $currentRound)
                ->with(['document.type']),
            'application.verificationLogs.actor',
            'periode',
            'submittedBy',
            'decidedBy',
        ]);

        $rejectedDocuments = $sanggahan->application->documentVerifications
            ->filter(fn ($verification) => $verification->result === DocumentVerificationResult::TIDAK_MEMENUHI)
            ->values();

        return view('operator.sanggahan.show', [
            'sanggahan' => $sanggahan,
            'application' => $sanggahan->application,
            'rejectedDocuments' => $rejectedDocuments,
            'documentVerificationRound' => $currentRound,
            'canReassessSanggahan' => AgencyVerificationService::canReassessSanggahan(
                $sanggahan->application,
                $request->user(),
            ),
        ]);
    }

    public function decide(
        SanggahanDecisionRequest $request,
        Sanggahan $sanggahan,
        SanggahanService $sanggahanService,
    ): RedirectResponse {
        $sanggahan->loadMissing('application');

        $this->authorize('decideSanggahan', $sanggahan->application);

        $sanggahanService->decide(
            $sanggahan,
            $request->user(),
            SanggahanStatus::from($request->validated('decision')),
            $request->validated('catatan_keputusan'),
        );

        return redirect()
            ->route('operator.sanggahan.show', $sanggahan)
            ->with('success', 'Keputusan sanggahan berhasil disimpan dan bersifat final.');
    }
}
