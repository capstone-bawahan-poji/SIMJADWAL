<?php

namespace App\Services\Scheduling;

use App\Enums\Constraint\ConstraintCode;
use App\Exceptions\Shared\ApiException;
use App\Models\Constraint\LecturerPreference;
use App\Models\MasterData\Course;
use App\Models\MasterData\CourseLecturer;
use App\Models\MasterData\Faculty;
use App\Models\MasterData\Lecturer;
use App\Models\MasterData\StudyProgram;
use App\Models\User;
use Illuminate\Database\DatabaseManager;
use Illuminate\Support\Collection;

/**
 * Automatic slot allocation for the faculty: hands its programs the cells they are short of, so
 * the faculty does not build the grid one click at a time. It only adds cells (what a program
 * already holds stays) and goes through RoomSlotAllocationService::sync, so the usual rules hold:
 * TPB and other faculties keep their rooms, and a published faculty is refused.
 *
 * Rooms come in sizes (tiers: the distinct room capacities). A class's tier is the smallest
 * room that seats it. Each round asks SlotSufficiencyService what every program is missing and
 * hands out one cell per missing meeting: the biggest tier first across all programs, so big
 * classes get the few big rooms before small classes do, and within a tier the programs take
 * turns (the longest queue first). A cell must seat the class, be a session of the course's SKS
 * type (a 3 SKS class needs a 150-minute session), sit in a slot the program's semester does not
 * spend on TPB, and have a lecturer free from TPB. Among those it prefers:
 *   1. a room at most one tier bigger than the class (two tiers up only when nothing else fits),
 *   2. a slot the same class group (program, semester, class: HC3) and the class's lecturer (HC2)
 *      have not been given yet,
 *   3. another day than the course's other meeting, then the class's own tier,
 *   4. the lecturers' wishes (SC_HINDARI, SC_INGIN), then the emptiest day for the group.
 * The sufficiency check only counts cells, so without (2) the GA got cells it could only use by
 * putting two classes of one group, or one lecturer, in the same slot; without (1) a small class
 * dodging a clash took a big room another program's big class needed.
 *
 * Programs get only what they are short of: the cells left over stay with the faculty as its
 * reserve, handed out later on a program's slot request. A simulation (dry run) computes
 * everything and rolls it back.
 */
readonly class AutoSlotAllocationService
{
    private const ROUNDS = 4;

    /** Reasons listed per program before "and N more". */
    private const MAX_REASONS = 5;

    public function __construct(
        private DatabaseManager $db,
        private RoomSlotAllocationService $allocations,
        private SlotSufficiencyService $sufficiency,
        private TpbOccupancyResolver $tpbOccupancy,
        private ProgramScheduleState $state,
    ) {}

    /**
     * @return array{programs: list<array<string, mixed>>, cells: list<array{time_slot_id: int, room_id: int, study_program_id: int}>}
     */
    public function fill(User $actor, Faculty $faculty, string $period, ?int $studyProgramId = null, bool $dryRun = false): array
    {
        $programs = $this->programs($faculty, $studyProgramId);
        if (! $dryRun) {
            return $this->run($actor, $faculty, $period, $programs);
        }

        $this->db->beginTransaction();
        try {
            return $this->run($actor, $faculty, $period, $programs);
        } finally {
            $this->db->rollBack();
        }
    }

    /**
     * Takes back every cell of the faculty's programs (or of one) whose schedule is still a draft,
     * so the allocation can start over.
     *
     * @return array{released: int, kept: int}
     */
    public function clear(User $actor, Faculty $faculty, string $period, ?int $studyProgramId = null): array
    {
        $ids = $this->programs($faculty, $studyProgramId)->pluck('id')->all();
        $statuses = $this->state->statuses($ids, $period);
        $cells = [];
        $kept = 0;
        foreach ($this->allocations->grid($faculty, $period)['cells'] as $cell) {
            if (! in_array($cell['study_program_id'], $ids, true)) {
                continue;
            }
            if ($cell['locked'] || ! $statuses[$cell['study_program_id']]->isEditable()) {
                $kept++;

                continue;
            }
            $cells[] = ['time_slot_id' => $cell['time_slot_id'], 'room_id' => $cell['room_id'], 'study_program_id' => null];
        }
        if ($cells === []) {
            return ['released' => 0, 'kept' => $kept];
        }

        return ['released' => $this->allocations->sync($actor, $faculty, $period, $cells)['released'], 'kept' => $kept];
    }

    /**
     * @return Collection<int, StudyProgram>
     */
    private function programs(Faculty $faculty, ?int $studyProgramId): Collection
    {
        $programs = StudyProgram::query()->where('faculty_id', $faculty->id)
            ->when($studyProgramId !== null, fn ($q) => $q->whereKey($studyProgramId))
            ->orderBy('code')->get();
        if ($studyProgramId !== null && $programs->isEmpty()) {
            throw ApiException::validation(['study_program_id' => [__('The study program does not belong to this faculty.')]]);
        }

        return $programs;
    }

    /**
     * @param  Collection<int, StudyProgram>  $programs
     * @return array{programs: list<array<string, mixed>>, cells: list<array{time_slot_id: int, room_id: int, study_program_id: int}>}
     */
    private function run(User $actor, Faculty $faculty, string $period, Collection $programs): array
    {
        $grid = $this->allocations->grid($faculty, $period);
        $ctx = $this->context($grid, $faculty, $period);
        $statuses = $this->state->statuses($programs->pluck('id')->all(), $period);

        $report = [];
        $open = [];
        foreach ($programs as $program) {
            $editable = $statuses[$program->id]->isEditable();
            $report[$program->id] = ['id' => $program->id, 'code' => $program->code, 'name' => $program->name, 'added' => 0, 'skipped' => $editable ? null : __('Its schedule is already handed to the faculty.')];
            if ($editable) {
                $open[$program->id] = $program;
            }
        }

        $added = [];
        $checks = array_map(fn (StudyProgram $program) => $this->sufficiency->check($program, $period, strictType: true), $open);
        for ($round = 0; $round < self::ROUNDS; $round++) {
            $queues = [];
            foreach ($checks as $id => $check) {
                if (! $check['sufficient']) {
                    $queues[$id] = $this->meetings($check['shortages'], $ctx);
                }
            }
            $batch = $this->deal($ctx, $queues);
            if ($batch === []) {
                break;
            }
            $this->allocations->sync($actor, $faculty, $period, $batch);
            foreach ($batch as $cell) {
                $report[$cell['study_program_id']]['added']++;
                $added[] = $cell;
            }
            foreach (array_keys($queues) as $id) {
                $checks[$id] = $this->sufficiency->check($open[$id], $period, strictType: true);
            }
        }

        $rows = [];
        foreach ($programs as $program) {
            $check = $checks[$program->id] ?? $this->sufficiency->check($program, $period, strictType: true);
            $rows[] = [
                ...$report[$program->id],
                'required_meetings' => $check['required_meetings'],
                'allocated_cells' => $check['allocated_cells'],
                'sufficient' => $check['sufficient'],
                'reasons' => $check['sufficient'] ? [] : $this->reasons($ctx, $program->id, $check['shortages']),
                'warnings' => $this->warnings($ctx, $program->id),
            ];
        }

        return ['programs' => $rows, 'cells' => $added];
    }

    /**
     * Everything the picks read, loaded once, plus what this fill has handed out so far.
     *
     * @param  array<string, mixed>  $grid
     * @return array<string, mixed>
     */
    private function context(array $grid, Faculty $faculty, string $period): array
    {
        $taken = [];
        foreach ($grid['cells'] as $cell) {
            $taken["{$cell['time_slot_id']}:{$cell['room_id']}"] = true;
        }

        $free = [];
        foreach ($grid['rooms'] as $room) {
            foreach ($grid['time_slots'] as $slot) {
                if (! isset($taken["{$slot['id']}:{$room['id']}"])) {
                    $free[] = ['time_slot_id' => $slot['id'], 'room_id' => $room['id'], 'capacity' => $room['capacity'], 'type' => $slot['type'], 'day' => $slot['day']];
                }
            }
        }
        // Seeded, so a run can be repeated and a simulation (dry run) matches the real one. The last tie-break.
        mt_srand(2026);
        shuffle($free);
        foreach ($free as $i => $cell) {
            $free[$i]['order'] = $i;
        }

        // Every program of the faculty: lecturers teach across programs, so HC2 is faculty-wide.
        $courses = Course::query()
            ->whereIn('study_program_id', StudyProgram::query()->where('faculty_id', $faculty->id)->select('id'))
            ->where('is_tpb', false)->where('is_active', true)
            ->whereIn('semester', Period::semesters($period))
            ->get(['id', 'study_program_id', 'code', 'name', 'semester', 'sks', 'parallel_class_count', 'class_capacity'])
            ->keyBy('id');
        $assignments = CourseLecturer::query()->whereIn('course_id', $courses->keys())->whereNotNull('lecturer_id')
            ->get(['course_id', 'class_number', 'lecturer_id']);
        $lecturers = $assignments->groupBy('course_id')->map(fn ($rows) => $rows->pluck('lecturer_id')->unique()->values()->all())->all();
        $classLecturers = $assignments->mapWithKeys(fn (CourseLecturer $row) => ["{$row->course_id}:{$row->class_number}" => $row->lecturer_id])->all();

        $wants = [];
        $avoids = [];
        $preferences = LecturerPreference::query()
            ->join('constraint_types', 'constraint_types.id', '=', 'lecturer_preferences.constraint_type_id')
            ->whereIn('lecturer_preferences.lecturer_id', $assignments->pluck('lecturer_id')->unique()->values())
            ->get(['lecturer_preferences.lecturer_id', 'lecturer_preferences.time_slot_id', 'constraint_types.code']);
        foreach ($preferences as $row) {
            if ($row->code === ConstraintCode::SC_INGIN->value) {
                $wants[$row->lecturer_id][$row->time_slot_id] = true;
            } elseif ($row->code === ConstraintCode::SC_HINDARI->value) {
                $avoids[$row->lecturer_id][$row->time_slot_id] = true;
            }
        }

        $tpb = $this->tpbOccupancy->forFaculty($faculty->id, $period);

        return [
            'free' => $free,
            'slot_count' => count($grid['time_slots']),
            'rooms' => $grid['rooms'],
            'tiers' => self::tiers($grid['rooms']),
            'courses' => $courses,
            'assignments' => $assignments,
            'lecturers' => $lecturers,
            'class_lecturers' => $classLecturers,
            'wants' => $wants,
            'avoids' => $avoids,
            'tpb_programs' => $tpb['programs'],
            'tpb_lecturers' => array_map(fn (array $slots) => array_flip($slots), $tpb['lecturers']),
            // What this fill handed out: [cohort][slot], [cohort][day], [lecturer][slot], [course][day].
            'cohort_use' => [],
            'cohort_day' => [],
            'lecturer_use' => [],
            'course_day' => [],
        ];
    }

    /**
     * One entry per missing meeting, the hardest to seat (biggest class) first. The shortage counts
     * meetings per course, so they are spread over its classes in turn (class A, B, A, B, ...).
     *
     * @param  list<array{course_id: int, meetings: int, min_capacity: int, slot_type: int}>  $shortages
     * @param  array<string, mixed>  $ctx
     * @return list<array{course_id: int, class: int, min_capacity: int, slot_type: int}>
     */
    private function meetings(array $shortages, array $ctx): array
    {
        $needs = [];
        foreach ($shortages as $short) {
            $classes = max(1, (int) ($ctx['courses'][$short['course_id']]->parallel_class_count ?? 1));
            for ($i = 0; $i < $short['meetings']; $i++) {
                $needs[] = ['course_id' => $short['course_id'], 'class' => $i % $classes + 1, 'min_capacity' => $short['min_capacity'], 'slot_type' => $short['slot_type']];
            }
        }
        usort($needs, fn (array $a, array $b) => [$b['min_capacity'], $a['course_id'], $a['class']] <=> [$a['min_capacity'], $b['course_id'], $b['class']]);

        return $needs;
    }

    /**
     * Distinct room capacities, smallest first.
     *
     * @param  list<array{capacity: int}>  $rooms
     * @return list<int>
     */
    public static function tiers(array $rooms): array
    {
        $tiers = array_values(array_unique(array_map('intval', array_column($rooms, 'capacity'))));
        sort($tiers);

        return $tiers;
    }

    /**
     * Index of the smallest tier that seats $seats; count($tiers) when no room does.
     *
     * @param  list<int>  $tiers
     */
    private static function tierOf(array $tiers, int $seats): int
    {
        foreach ($tiers as $i => $capacity) {
            if ($capacity >= $seats) {
                return $i;
            }
        }

        return count($tiers);
    }

    /**
     * Missing meetings go out by tier, the biggest first, and in turns within a tier.
     *
     * @param  array<string, mixed>  $ctx
     * @param  array<int, list<array<string, mixed>>>  $queues
     * @return list<array{time_slot_id: int, room_id: int, study_program_id: int}>
     */
    private function deal(array &$ctx, array $queues): array
    {
        $byTier = [];
        foreach ($queues as $programId => $queue) {
            foreach ($queue as $need) {
                $byTier[self::tierOf($ctx['tiers'], $need['min_capacity'])][$programId][] = $need;
            }
        }
        krsort($byTier);

        $batch = [];
        foreach ($byTier as $tierQueues) {
            $batch = [...$batch, ...$this->turns($ctx, $tierQueues)];
        }

        return $batch;
    }

    /**
     * Hands out the queues in turns, the longest queue first, so every program gets its share of
     * the good cells.
     *
     * @param  array<string, mixed>  $ctx
     * @param  array<int, list<array<string, mixed>>>  $queues
     * @return list<array{time_slot_id: int, room_id: int, study_program_id: int}>
     */
    private function turns(array &$ctx, array $queues): array
    {
        uksort($queues, fn (int $a, int $b) => [count($queues[$b]), $a] <=> [count($queues[$a]), $b]);
        $longest = $queues === [] ? 0 : max(array_map('count', $queues));

        $batch = [];
        for ($turn = 0; $turn < $longest; $turn++) {
            foreach ($queues as $programId => $queue) {
                if (! isset($queue[$turn])) {
                    continue;
                }
                $need = $queue[$turn];
                $index = $this->pickMeeting($ctx, $programId, $need);
                if ($index !== null) {
                    $batch[] = $this->take($ctx, $index, $programId, $need);
                }
            }
        }

        return $batch;
    }

    /**
     * The free cell for one missing meeting (see the class comment for the order).
     *
     * @param  array<string, mixed>  $ctx
     * @param  array{course_id: int, class: int, min_capacity: int, slot_type: int}  $need
     */
    private function pickMeeting(array $ctx, int $programId, array $need): ?int
    {
        $course = $ctx['courses'][$need['course_id']] ?? null;
        $cohort = "{$programId}:{$course?->semester}:{$need['class']}";
        $lecturers = $this->lecturersOf($ctx, $need);
        $blocked = array_flip($ctx['tpb_programs'][$programId][$course?->semester] ?? []);
        $tier = self::tierOf($ctx['tiers'], $need['min_capacity']);

        $best = null;
        $bestKey = null;
        foreach ($ctx['free'] as $i => $cell) {
            $slot = $cell['time_slot_id'];
            if ($cell['type'] !== $need['slot_type'] || $cell['capacity'] < $need['min_capacity'] || isset($blocked[$slot]) || $this->allBusyInTpb($ctx, $lecturers, $slot)) {
                continue;
            }
            $clash = $ctx['cohort_use'][$cohort][$slot] ?? 0;
            $avoid = 0;
            $want = 0;
            foreach ($lecturers as $lecturer) {
                $clash += $ctx['lecturer_use'][$lecturer][$slot] ?? 0;
                $avoid += isset($ctx['avoids'][$lecturer][$slot]) ? 1 : 0;
                $want += isset($ctx['wants'][$lecturer][$slot]) ? 1 : 0;
            }
            $waste = self::tierOf($ctx['tiers'], $cell['capacity']) - $tier;
            $key = [
                max(0, $waste - 1),
                $clash,
                isset($ctx['course_day'][$need['course_id']][$cell['day']]) ? 1 : 0,
                $waste,
                $avoid,
                -$want,
                $ctx['cohort_day'][$cohort][$cell['day']] ?? 0,
                $cell['order'],
            ];
            if ($bestKey === null || $key < $bestKey) {
                $best = $i;
                $bestKey = $key;
            }
        }

        return $best;
    }

    /**
     * The lecturer of the meeting's class, or every lecturer of the course when the class has none.
     *
     * @param  array<string, mixed>  $ctx
     * @param  array{course_id: int, class: int}  $need
     * @return list<int>
     */
    private function lecturersOf(array $ctx, array $need): array
    {
        $lecturer = $ctx['class_lecturers']["{$need['course_id']}:{$need['class']}"] ?? null;

        return $lecturer !== null ? [$lecturer] : ($ctx['lecturers'][$need['course_id']] ?? []);
    }

    /**
     * @param  array<string, mixed>  $ctx
     * @param  list<int>  $lecturers
     */
    private function allBusyInTpb(array $ctx, array $lecturers, int $slot): bool
    {
        if ($lecturers === []) {
            return false;
        }
        foreach ($lecturers as $lecturer) {
            if (! isset($ctx['tpb_lecturers'][$lecturer][$slot])) {
                return false;
            }
        }

        return true;
    }

    /**
     * Takes the cell out of the free list and remembers who now sits in its slot.
     *
     * @param  array<string, mixed>  $ctx
     * @param  array{course_id: int, class: int}  $need
     * @return array{time_slot_id: int, room_id: int, study_program_id: int}
     */
    private function take(array &$ctx, int $index, int $programId, array $need): array
    {
        $cell = $ctx['free'][$index];
        unset($ctx['free'][$index]);
        $slot = $cell['time_slot_id'];

        $course = $ctx['courses'][$need['course_id']] ?? null;
        if ($course !== null) {
            $cohort = "{$programId}:{$course->semester}:{$need['class']}";
            $ctx['cohort_use'][$cohort][$slot] = ($ctx['cohort_use'][$cohort][$slot] ?? 0) + 1;
            $ctx['cohort_day'][$cohort][$cell['day']] = ($ctx['cohort_day'][$cohort][$cell['day']] ?? 0) + 1;
            $ctx['course_day'][$need['course_id']][$cell['day']] = true;
            foreach ($this->lecturersOf($ctx, $need) as $lecturer) {
                $ctx['lecturer_use'][$lecturer][$slot] = ($ctx['lecturer_use'][$lecturer][$slot] ?? 0) + 1;
            }
        }

        return ['time_slot_id' => $slot, 'room_id' => $cell['room_id'], 'study_program_id' => $programId];
    }

    /**
     * Why the meetings left over found no cell, one line per course.
     *
     * @param  array<string, mixed>  $ctx
     * @param  list<array{course_id: int, code: string, name: string, meetings: int, min_capacity: int, slot_type: int}>  $shortages
     * @return list<string>
     */
    private function reasons(array $ctx, int $programId, array $shortages): array
    {
        $largestRoom = max([0, ...array_column($ctx['rooms'], 'capacity')]);
        $lines = [];
        foreach ($shortages as $short) {
            $course = $ctx['courses'][$short['course_id']] ?? null;
            $lecturers = $ctx['lecturers'][$short['course_id']] ?? [];
            $blocked = array_flip($ctx['tpb_programs'][$programId][$course?->semester] ?? []);
            $usable = array_filter(
                array_unique(array_column($ctx['free'], 'time_slot_id')),
                fn (int $slot) => ! isset($blocked[$slot]) && ! $this->allBusyInTpb($ctx, $lecturers, $slot),
            );
            $fitting = array_filter($ctx['free'], fn (array $cell) => $cell['type'] === $short['slot_type'] && $cell['capacity'] >= $short['min_capacity'] && in_array($cell['time_slot_id'], $usable, true));
            $params = ['course' => $short['name'], 'meetings' => $short['meetings'], 'seats' => $short['min_capacity'], 'session' => $short['slot_type'] === 3 ? __('sessions 1 and 3') : __('sessions 2 and 4')];

            $lines[] = match (true) {
                $short['min_capacity'] > $largestRoom => __(':course (:meetings meetings): no room seats :seats.', $params),
                $usable === [] => __(':course (:meetings meetings): its lecturers teach TPB, or its semester has TPB, in every free slot.', $params),
                $fitting === [] => __(':course (:meetings meetings): no free cell in :session seating :seats is left.', $params),
                default => __(':course (:meetings meetings): the free cells left are taken by other meetings it could use.', $params),
            };
        }

        if (count($lines) > self::MAX_REASONS) {
            $more = count($lines) - self::MAX_REASONS;
            $lines = [...array_slice($lines, 0, self::MAX_REASONS), __('and :count more courses.', ['count' => $more])];
        }

        return $lines;
    }

    /**
     * Clashes no allocation can prevent: a semester (one class group) with more meetings than the
     * week has slots free from TPB (HC3), a lecturer with more meetings than slots (HC2).
     *
     * @param  array<string, mixed>  $ctx
     * @return list<string>
     */
    private function warnings(array $ctx, int $programId): array
    {
        $warnings = [];
        $courses = $ctx['courses']->where('study_program_id', $programId);
        $meetingsOf = fn (Course $course) => $course->sks === 4 ? 2 : 1;

        foreach ($courses->groupBy('semester')->sortKeys() as $semester => $group) {
            $meetings = $group->sum($meetingsOf);
            $open = $ctx['slot_count'] - count(array_unique($ctx['tpb_programs'][$programId][$semester] ?? []));
            if ($meetings > $open) {
                $warnings[] = __('Semester :semester has :meetings meetings a week but only :slots slots free from TPB: its classes will clash (HC3).', ['semester' => $semester, 'meetings' => $meetings, 'slots' => $open]);
            }
        }

        $load = [];
        foreach ($ctx['assignments'] as $row) {
            $course = $ctx['courses'][$row->course_id] ?? null;
            if ($course !== null) {
                $load[$row->lecturer_id] = ($load[$row->lecturer_id] ?? 0) + $meetingsOf($course);
            }
        }
        $own = $ctx['assignments']->filter(fn ($row) => isset($courses[$row->course_id]))->pluck('lecturer_id')->unique();
        $over = $own->filter(fn (int $id) => $ctx['slot_count'] < $load[$id] + count($ctx['tpb_lecturers'][$id] ?? []))->values();
        if ($over->isNotEmpty()) {
            foreach (Lecturer::query()->whereKey($over)->orderBy('name')->get(['id', 'name']) as $lecturer) {
                $warnings[] = __(':name teaches :meetings meetings a week, more than the :slots slots: a lecturer clash (HC2) cannot be avoided.', [
                    'name' => $lecturer->name,
                    'meetings' => $load[$lecturer->id] + count($ctx['tpb_lecturers'][$lecturer->id] ?? []),
                    'slots' => $ctx['slot_count'],
                ]);
            }
        }

        return $warnings;
    }
}
