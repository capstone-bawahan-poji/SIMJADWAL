<?php

namespace App\Services\Scheduling;

use App\Models\MasterData\Course;

/**
 * Demand side of the faculty's slot balance (the "kebutuhan vs ketersediaan" sheet a faculty
 * keeps by hand): the meetings each program needs a week, by room size and slot type. A
 * meeting counts in the smallest tier (room capacity) that seats its class, and in the slot type
 * of its SKS (3 SKS in type 3, 2 and 4 SKS in type 2; 4 SKS meets twice). The supply side is the
 * grid itself, so the page counts it with the unsaved changes.
 */
readonly class SlotBalanceService
{
    /**
     * @param  list<int>  $programIds
     * @param  list<int>  $tiers  room capacities, smallest first
     * @return array<int, array{by_tier: array<int, array<int, int>>, unfit: int}> keyed by program id; unfit = meetings no room seats
     */
    public function demand(array $programIds, string $period, array $tiers): array
    {
        $demand = array_fill_keys($programIds, ['by_tier' => [], 'unfit' => 0]);

        $courses = Course::query()
            ->whereIn('study_program_id', $programIds)
            ->where('is_tpb', false)->where('is_active', true)
            ->whereIn('semester', Period::semesters($period))
            ->get(['study_program_id', 'sks', 'parallel_class_count', 'class_capacity']);

        foreach ($courses as $course) {
            $meetings = ($course->parallel_class_count ?? 1) * ($course->sks === 4 ? 2 : 1);
            $tier = collect($tiers)->first(fn (int $capacity) => $capacity >= $course->class_capacity);
            if ($tier === null) {
                $demand[$course->study_program_id]['unfit'] += $meetings;

                continue;
            }
            $type = SlotSufficiencyService::slotType($course->sks);
            $demand[$course->study_program_id]['by_tier'][$tier][$type] = ($demand[$course->study_program_id]['by_tier'][$tier][$type] ?? 0) + $meetings;
        }

        return $demand;
    }
}
