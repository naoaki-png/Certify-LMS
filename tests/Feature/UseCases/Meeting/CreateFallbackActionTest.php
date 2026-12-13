<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Enrollment;
use App\Models\User;
use App\UseCases\Meeting\CreateFallbackAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class CreateFallbackActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_returns_only_learning_and_passed_enrollments_of_the_user(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $other = User::factory()->student()->inProgress()->create();
        $learning = Enrollment::factory()->for($student, 'user')->learning()->create();
        $passed = Enrollment::factory()->for($student, 'user')->passed()->create();
        Enrollment::factory()->for($student, 'user')->failed()->create();
        Enrollment::factory()->for($other, 'user')->learning()->create();

        $result = app(CreateFallbackAction::class)($student);

        $this->assertEqualsCanonicalizing([$learning->id, $passed->id], $result->pluck('id')->all());
        $this->assertTrue($result->every(fn (Enrollment $e) => $e->relationLoaded('certification')));
    }

    public function test_returns_empty_collection_without_user(): void
    {
        $result = app(CreateFallbackAction::class)(null);

        $this->assertTrue($result->isEmpty());
    }
}
