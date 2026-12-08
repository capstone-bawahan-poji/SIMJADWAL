<?php

namespace App\Http\Requests\Scheduling;

/**
 * Automatic slot allocation and clear. study_program_id: only that program (else every program of the
 * faculty). dry_run: simulate, report what would change and change nothing.
 */
class AutoSlotAllocationRequest extends FacultyPeriodRequest
{
    public function rules(): array
    {
        return [
            ...parent::rules(),
            'study_program_id' => ['nullable', 'integer'],
            'dry_run' => ['sometimes', 'boolean'],
        ];
    }

    public function studyProgramId(): ?int
    {
        $id = $this->validated('study_program_id');

        return $id === null ? null : (int) $id;
    }
}
