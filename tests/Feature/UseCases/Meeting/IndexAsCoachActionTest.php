<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Meeting\IndexAsCoachAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IndexAsCoachActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_filter_lists_only_own_upcoming_meetings_in_ascending_order(): void
    {
        $coach = User::factory()->coach()->create();
        $otherCoach = User::factory()->coach()->create();
        $student = User::factory()->student()->inProgress()->create();
        $later = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(5)->startOfHour(),
        ]);
        $sooner = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(2)->startOfHour(),
        ]);
        Meeting::factory()->reserved()->forCoach($otherCoach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);

        $result = app(IndexAsCoachAction::class)($coach, []);

        $this->assertSame('upcoming', $result['filter']);
        $this->assertSame([$sooner->id, $later->id], $result['meetings']->pluck('id')->all());
        $this->assertNull($result['studentFilter']);
        $this->assertNull($result['enrollmentFilter']);
    }

    public function test_student_filter_narrows_to_that_student(): void
    {
        $coach = User::factory()->coach()->create();
        $student = User::factory()->student()->inProgress()->create();
        $otherStudent = User::factory()->student()->inProgress()->create();
        $target = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(2)->startOfHour(),
        ]);
        Meeting::factory()->reserved()->forCoach($coach)->forStudent($otherStudent)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);

        $result = app(IndexAsCoachAction::class)($coach, ['filter' => 'all', 'student' => $student->id]);

        $this->assertSame([$target->id], $result['meetings']->pluck('id')->all());
        $this->assertSame($student->id, $result['studentFilter']);
    }

    public function test_past_filter_lists_finished_meetings_newest_first(): void
    {
        $coach = User::factory()->coach()->create();
        $student = User::factory()->student()->inProgress()->create();
        $older = Meeting::factory()->completed()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->subDays(10)->startOfHour(),
        ]);
        $newer = Meeting::factory()->completed()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->subDays(2)->startOfHour(),
        ]);
        Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(2)->startOfHour(),
        ]);

        $result = app(IndexAsCoachAction::class)($coach, ['filter' => 'past']);

        $this->assertSame([$newer->id, $older->id], $result['meetings']->pluck('id')->all());
    }
}
