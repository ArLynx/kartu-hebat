<?php

namespace App\Services;

use App\Enums\ApplicationStatus;
use App\Enums\ApplicationType;
use App\Models\Application;
use Illuminate\Support\Collection;

class SelectionDecisionPlanner
{
    public function __construct(
        private readonly SelectionScoringService $scoring,
    ) {}

    /**
     * Plan decisions for one application type.
     *
     * Manual decisions always win. Automatic acceptance fills the remaining
     * slots using the same cross-candidate ordering as the ranking engine, so
     * the total never exceeds the quota across jalur.
     *
     * @param  Collection<int, Application>  $applications
     * @return array<int, ApplicationStatus>
     */
    public function plan(Collection $applications, ApplicationType $type, int $quota): array
    {
        $applications->each(function (Application $application): void {
            $application->selection?->setRelation('application', $application);
        });

        $manualAccepted = $applications
            ->filter(fn (Application $application): bool => $application->selection?->manualDecisionStatus() === ApplicationStatus::DITERIMA)
            ->count();

        $remainingSlots = max(0, $quota - $manualAccepted);

        $ordered = $applications
            ->sort(function (Application $left, Application $right) use ($type): int {
                $leftSelection = $left->selection;
                $rightSelection = $right->selection;

                if ($leftSelection && $rightSelection) {
                    return $this->scoring->compareSelections($leftSelection, $rightSelection, $type);
                }

                if ($leftSelection) {
                    return -1;
                }

                if ($rightSelection) {
                    return 1;
                }

                return $left->getKey() <=> $right->getKey();
            })
            ->values();

        $decisions = [];
        $automaticAccepted = 0;

        foreach ($ordered as $application) {
            $manualDecision = $application->selection?->manualDecisionStatus();

            if ($manualDecision !== null) {
                $decisions[$application->getKey()] = $manualDecision;

                continue;
            }

            if ($automaticAccepted < $remainingSlots) {
                $decisions[$application->getKey()] = ApplicationStatus::DITERIMA;
                $automaticAccepted++;

                continue;
            }

            $decisions[$application->getKey()] = ApplicationStatus::DITOLAK;
        }

        return $decisions;
    }
}
