<?php

namespace Database\Seeders\Demo;

use App\Enums\Constraint\ConstraintCode;
use App\Enums\Constraint\ConstraintStatus;
use App\Models\Constraint\ConstraintType;
use App\Models\Constraint\LecturerPreference;
use App\Models\MasterData\Course;
use App\Models\MasterData\CourseLecturer;
use App\Models\MasterData\Lecturer;
use App\Models\MasterData\StudyProgram;
use App\Models\MasterData\TimeSlot;
use Illuminate\Database\Seeder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Loads anonymized demo master data from database/seeders/data/master/{Str::slug(study program name)}.json:
 *
 *   prefix         two-letter program code, also used for admin account emails
 *   fixed_classes  optional; true when the classes listed are the program's real class mapping
 *   lecturers      [{nip, name, email?}] (email is only used by DemoAccountSeeder)
 *   courses        [{code, name, sks, semester, classes: [{class_number, lecturer_nip}]}]
 *   preferences    [{lecturer_nip, constraint_code, day, session}]
 *
 * Two passes, because a lecturer may teach in another program: all lecturers and courses first,
 * then teaching assignments and preferences with a global lecturer_nip lookup.
 * Every seeded program is marked as submitted.
 *
 * Class sizes come from database/seeders/data/cohorts.json: students per cohort, per program code
 * and semester ("1" to "8"): 70-90, except Matematika and Fisika with at most 30. A course
 * splits its cohort into classes of at most CLASS_SIZE students; a 2 SKS course of at most
 * LECTURE_SIZE stays one big class. A semester with more than ELECTIVE_COURSES courses holds
 * electives: each student takes about COURSE_LOAD of them, so a course gets its share of the
 * cohort (at least MIN_ELECTIVE). The classes listed in the program file give the lecturers,
 * reused in turn when the plan has more classes. A program with fixed_classes keeps its listed
 * classes and lecturers as they are and only gets its class size from the cohort; a program
 * without a cohort keeps its listed classes and the default class size.
 */
class MasterDataSeeder extends Seeder
{
    private const CLASS_SIZE = 45;

    private const LECTURE_SIZE = 85;

    private const ELECTIVE_COURSES = 10;

    private const COURSE_LOAD = 8;

    private const MIN_ELECTIVE = 15;

    /** @var array<string, int> course code => classes */
    private array $classes = [];

    public function run(): void
    {
        $programs = self::programs();
        $cohorts = json_decode(file_get_contents(database_path('seeders/data/cohorts.json')), true, flags: JSON_THROW_ON_ERROR);

        foreach ($programs as ['program' => $studyProgram, 'data' => $data]) {
            $this->seedLecturers($data['lecturers'], $studyProgram);
            $this->seedCourses($data['courses'], $studyProgram, $cohorts[$studyProgram->code] ?? null, $data['fixed_classes'] ?? false);
        }

        $lecturerIds = Lecturer::query()->pluck('id', 'nip');
        $courseIds = Course::query()->pluck('id', 'code');
        $timeSlotIds = TimeSlot::query()->get()->mapWithKeys(fn (TimeSlot $slot) => ["{$slot->day->value}-{$slot->session}" => $slot->id]);
        $constraintTypeIds = ConstraintType::query()->pluck('id', 'code');

        foreach ($programs as ['program' => $studyProgram, 'data' => $data]) {
            $this->seedCourseLecturers($data['courses'], $courseIds, $lecturerIds);
            $this->seedPreferences($data['preferences'], $lecturerIds, $timeSlotIds, $constraintTypeIds);

            $studyProgram->update([
                'constraint_status' => ConstraintStatus::SUBMITTED,
                'constraint_submitted_at' => $studyProgram->constraint_submitted_at ?? now(),
            ]);
        }
    }

    /**
     * @return Collection<string, array{program: StudyProgram, data: array<string, mixed>}> slug => program and file contents
     */
    public static function programs(): Collection
    {
        $programs = StudyProgram::query()->get()->keyBy(fn (StudyProgram $program) => Str::slug($program->name));

        return collect(glob(database_path('seeders/data/master/*.json')) ?: [])
            ->mapWithKeys(function (string $path) use ($programs) {
                $slug = basename($path, '.json');

                if (! $programs->has($slug)) {
                    throw new RuntimeException("Demo data file [{$slug}.json] does not match any study program slug.");
                }

                return [$slug => [
                    'program' => $programs->get($slug),
                    'data' => json_decode(file_get_contents($path), true, flags: JSON_THROW_ON_ERROR),
                ]];
            });
    }

    /**
     * @param  list<array{nip: string, name: string}>  $lecturers
     */
    private function seedLecturers(array $lecturers, StudyProgram $studyProgram): void
    {
        foreach ($lecturers as $lecturer) {
            Lecturer::query()->updateOrCreate(
                ['nip' => $lecturer['nip']],
                ['study_program_id' => $studyProgram->id, 'name' => $lecturer['name'], 'title' => null],
            );
        }
    }

    /**
     * Classes and class size of one course (see the class comment).
     *
     * @param  int|null  $classes  the program's own class count (fixed_classes), else planned here
     * @return array{classes: int, capacity: int}
     */
    public static function classPlan(int $cohort, int $sks, int $coursesInSemester, ?int $classes = null): array
    {
        $students = $coursesInSemester > self::ELECTIVE_COURSES
            ? max(self::MIN_ELECTIVE, (int) ceil($cohort * self::COURSE_LOAD / $coursesInSemester))
            : $cohort;
        $classes ??= $sks === 2 && $students <= self::LECTURE_SIZE ? 1 : max(1, (int) ceil($students / self::CLASS_SIZE));

        return ['classes' => $classes, 'capacity' => (int) ceil($students / $classes)];
    }

    /**
     * @param  list<array<string, mixed>>  $courses
     * @param  array<int, int>|null  $cohorts  semester => students per cohort
     */
    private function seedCourses(array $courses, StudyProgram $studyProgram, ?array $cohorts, bool $fixedClasses): void
    {
        $perSemester = collect($courses)->countBy('semester');

        foreach ($courses as $course) {
            $plan = $cohorts === null
                ? ['classes' => count($course['classes']), 'capacity' => config('seeding.class_capacity')]
                : self::classPlan($cohorts[$course['semester']], $course['sks'], $perSemester[$course['semester']], $fixedClasses ? count($course['classes']) : null);
            $this->classes[$course['code']] = $plan['classes'];

            Course::query()->updateOrCreate(
                ['code' => $course['code']],
                [
                    'study_program_id' => $studyProgram->id,
                    'name' => $course['name'],
                    'sks' => $course['sks'],
                    'semester' => $course['semester'],
                    'parallel_class_count' => $plan['classes'],
                    'class_capacity' => $plan['capacity'],
                ],
            );
        }
    }

    /**
     * @param  list<array<string, mixed>>  $courses
     * @param  Collection<string, int>  $courseIds
     * @param  Collection<string, int>  $lecturerIds
     */
    private function seedCourseLecturers(array $courses, Collection $courseIds, Collection $lecturerIds): void
    {
        foreach ($courses as $course) {
            $courseId = $this->id($courseIds, $course['code'], 'Course');
            $listed = array_values($course['classes']);
            $count = $this->classes[$course['code']] ?? count($listed);
            for ($number = 1; $number <= $count; $number++) {
                CourseLecturer::query()->updateOrCreate(
                    ['course_id' => $courseId, 'class_number' => $number],
                    ['lecturer_id' => $this->id($lecturerIds, $listed[($number - 1) % count($listed)]['lecturer_nip'], 'Lecturer')],
                );
            }
            // A re-seed with fewer classes drops the classes that no longer exist.
            CourseLecturer::query()->where('course_id', $courseId)->whereNull('tpb_offering_id')->where('class_number', '>', $count)->delete();
        }
    }

    /**
     * @param  list<array<string, mixed>>  $preferences
     * @param  Collection<string, int>  $lecturerIds
     * @param  Collection<string, int>  $timeSlotIds
     * @param  Collection<string, int>  $constraintTypeIds
     */
    private function seedPreferences(array $preferences, Collection $lecturerIds, Collection $timeSlotIds, Collection $constraintTypeIds): void
    {
        foreach ($preferences as $preference) {
            $code = ConstraintCode::from($preference['constraint_code']);

            if (! in_array($code, ConstraintCode::preferenceCodes(), true)) {
                throw new RuntimeException("Preference code [{$code->value}] must be SC_INGIN or SC_HINDARI.");
            }

            LecturerPreference::query()->updateOrCreate(
                [
                    'lecturer_id' => $this->id($lecturerIds, $preference['lecturer_nip'], 'Lecturer'),
                    'time_slot_id' => $this->id($timeSlotIds, "{$preference['day']}-{$preference['session']}", 'Time slot'),
                ],
                ['constraint_type_id' => $constraintTypeIds[$code->value]],
            );
        }
    }

    /**
     * @param  Collection<string, int>  $ids
     */
    private function id(Collection $ids, string $key, string $label): int
    {
        return $ids->get($key) ?? throw new RuntimeException("{$label} [{$key}] not found.");
    }
}
