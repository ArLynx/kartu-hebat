<?php

namespace App\Http\Controllers\Operator;

use App\Enums\UserRole;
use App\Enums\VerificationDecision;
use App\Http\Controllers\Controller;
use App\Http\Requests\VerificationRequest;
use App\Models\Application;
use App\Services\AgencyVerificationService;

class VerificationController extends Controller
{
    public function store(
        VerificationRequest $request,
        Application $application,
        AgencyVerificationService $agencyVerification,
    ) {
        $this->authorize('verify', $application);
        $data = $request->validated();

        $agencyVerification->submitDecision(
            $application,
            $request->user(),
            VerificationDecision::from($data['decision']),
            $data['notes'] ?? null,
            isset($data['desil']) ? (int) $data['desil'] : null,
        );

        if ($request->user()->role === UserRole::OPERATOR_KABUPATEN) {
            $sanggahan = $application->sanggahan()->first();

            if ($sanggahan) {
                return redirect()
                    ->route('operator.sanggahan.show', $sanggahan)
                    ->with('success', 'Penilaian ulang sanggahan berhasil disimpan.');
            }
        }

        return redirect()
            ->route('operator.applications.index')
            ->with('success', 'Keputusan verifikasi berhasil disimpan.');
    }
}
