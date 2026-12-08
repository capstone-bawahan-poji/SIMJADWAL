<?php

namespace App\Http\Controllers\Api\Internal\Scheduling;

use App\Http\Controllers\Api\ApiController;
use App\Http\Requests\Scheduling\AutoSlotAllocationRequest;
use App\Http\Requests\Scheduling\FacultyPeriodRequest;
use App\Http\Requests\Scheduling\PeriodRequest;
use App\Http\Requests\Scheduling\SyncRoomSlotsRequest;
use App\Models\MasterData\StudyProgram;
use App\Services\Scheduling\AutoSlotAllocationService;
use App\Services\Scheduling\RoomSlotAllocationService;
use App\Services\Scheduling\SlotBalanceService;
use App\Services\Scheduling\SlotSufficiencyService;
use Illuminate\Http\JsonResponse;

/**
 * Cells (period, slot, room) the faculty hands to its study programs, and whether a program's
 * cells hold its classes.
 */
class RoomSlotAllocationController extends ApiController
{
    public function __construct(
        protected readonly RoomSlotAllocationService $allocations,
        protected readonly SlotSufficiencyService $sufficiency,
        protected readonly AutoSlotAllocationService $autoAllocation,
        protected readonly SlotBalanceService $balance,
    ) {}

    public function index(FacultyPeriodRequest $request): JsonResponse
    {
        $faculty = $request->faculty();
        $this->authorize('viewRoomSlots', $faculty);

        return $this->response($this->withSufficiency($this->allocations->grid($faculty, $request->period())));
    }

    public function sync(SyncRoomSlotsRequest $request): JsonResponse
    {
        $faculty = $request->faculty();
        $this->authorize('manageRoomSlots', $faculty);
        $period = $request->validated('period');

        return $this->response([
            ...$this->allocations->sync($request->user(), $faculty, $period, $request->cells()),
            'grid' => $this->withSufficiency($this->allocations->grid($faculty, $period)),
        ]);
    }

    /**
     * Gives the programs the cells they are short of; the rest stays with the faculty as its
     * reserve. dry_run simulates: it reports the cells it would hand out and changes nothing.
     */
    public function autoAllocate(AutoSlotAllocationRequest $request): JsonResponse
    {
        $faculty = $request->faculty();
        $this->authorize('manageRoomSlots', $faculty);
        $period = $request->period();

        $result = $this->autoAllocation->fill($request->user(), $faculty, $period, $request->studyProgramId(), $request->boolean('dry_run'));

        return $this->response([
            ...$result,
            'dry_run' => $request->boolean('dry_run'),
            'grid' => $this->withSufficiency($this->allocations->grid($faculty, $period)),
        ]);
    }

    /**
     * Takes back the cells of every program (or of one) still drafting its schedule, so the
     * allocation can start over.
     */
    public function clear(AutoSlotAllocationRequest $request): JsonResponse
    {
        $faculty = $request->faculty();
        $this->authorize('manageRoomSlots', $faculty);
        $period = $request->period();

        return $this->response([
            ...$this->autoAllocation->clear($request->user(), $faculty, $period, $request->studyProgramId()),
            'grid' => $this->withSufficiency($this->allocations->grid($faculty, $period)),
        ]);
    }

    /**
     * Takes back the cells the programs (or one) hold but their active runs do not use. dry_run
     * reports and changes nothing.
     */
    public function releaseUnused(AutoSlotAllocationRequest $request): JsonResponse
    {
        $faculty = $request->faculty();
        $this->authorize('manageRoomSlots', $faculty);
        $period = $request->period();

        return $this->response([
            ...$this->allocations->releaseUnused($request->user(), $faculty, $period, $request->studyProgramId(), $request->boolean('dry_run')),
            'dry_run' => $request->boolean('dry_run'),
            'grid' => $this->withSufficiency($this->allocations->grid($faculty, $period)),
        ]);
    }

    /**
     * Adds whether each program's cells hold its classes, so the faculty sees who is short, and
     * the meetings it needs per room size and slot type (tiers = room capacities), for the slot
     * balance.
     *
     * @param  array<string, mixed>  $grid
     * @return array<string, mixed>
     */
    private function withSufficiency(array $grid): array
    {
        $programs = StudyProgram::query()->whereIn('id', array_column($grid['study_programs'], 'id'))->get()->keyBy('id');
        $tiers = AutoSlotAllocationService::tiers($grid['rooms']);
        $demand = $this->balance->demand($programs->keys()->all(), $grid['period'], $tiers);
        $grid['tiers'] = $tiers;
        $grid['study_programs'] = array_map(function (array $row) use ($programs, $grid, $demand) {
            $check = $this->sufficiency->check($programs[$row['id']], $grid['period']);

            return [
                ...$row,
                'required_meetings' => $check['required_meetings'],
                'required_by_type' => $check['required_by_type'],
                'required_by_tier' => (object) $demand[$row['id']]['by_tier'],
                'unfit_meetings' => $demand[$row['id']]['unfit'],
                'sufficient' => $check['sufficient'],
            ];
        }, $grid['study_programs']);

        return $grid;
    }

    public function program(PeriodRequest $request, StudyProgram $studyProgram): JsonResponse
    {
        $this->authorize('viewRoomSlots', $studyProgram);
        $period = $request->period();

        return $this->response([
            'period' => $period,
            'cells' => $this->allocations->cellsOf($studyProgram, $period),
            'sufficiency' => $this->sufficiency->check($studyProgram, $period),
        ]);
    }
}
