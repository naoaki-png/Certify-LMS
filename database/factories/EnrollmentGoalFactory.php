<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Models\Enrollment;
use App\Models\EnrollmentGoal;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<EnrollmentGoal>
 */
class EnrollmentGoalFactory extends Factory
{
    protected $model = EnrollmentGoal::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'enrollment_id' => Enrollment::factory(),
            'title' => '過去問を 1 年分解き終える',
            'description' => null,
            'target_date' => now()->addDays(14)->toDateString(),
            'achieved_at' => null,
        ];
    }

    public function forEnrollment(Enrollment $enrollment): static
    {
        return $this->state(fn () => ['enrollment_id' => $enrollment->id]);
    }

    public function achieved(): static
    {
        return $this->state(fn () => ['achieved_at' => now()]);
    }

    public function withoutTargetDate(): static
    {
        return $this->state(fn () => ['target_date' => null]);
    }

    public function dueOn(string $date): static
    {
        return $this->state(fn () => ['target_date' => $date]);
    }
}
