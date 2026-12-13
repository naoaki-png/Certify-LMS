<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Meeting\IndexAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class IndexActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_default_filter_lists_only_own_upcoming_meetings_with_remaining_quota(): void
    {
        $student = User::factory()->student()->inProgress()->create(['max_meetings' => 4]);
        $other = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        $upcoming = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);
        $completed = Meeting::factory()->completed()->forCoach($coach)->forStudent($student)->create();
        $othersMeeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($other)->create([
            'scheduled_at' => now()->addDays(4)->startOfHour(),
        ]);

        $result = app(IndexAction::class)($student, null);

        $this->assertSame('upcoming', $result['filter']);
        $this->assertSame([$upcoming->id], $result['meetings']->pluck('id')->all());
        $this->assertNotContains($completed->id, $result['meetings']->pluck('id')->all());
        $this->assertNotContains($othersMeeting->id, $result['meetings']->pluck('id')->all());
        $this->assertSame(4, $result['meetingsRemaining']);
    }

    public function test_past_filter_lists_canceled_and_completed_meetings(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(3)->startOfHour(),
        ]);
        $canceled = Meeting::factory()->canceled()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(5)->startOfHour(),
        ]);
        $completed = Meeting::factory()->completed()->forCoach($coach)->forStudent($student)->create();

        $result = app(IndexAction::class)($student, 'past');

        $this->assertSame('past', $result['filter']);
        $this->assertEqualsCanonicalizing(
            [$canceled->id, $completed->id],
            $result['meetings']->pluck('id')->all(),
        );
    }

    public function test_all_filter_lists_every_meeting_in_descending_order(): void
    {
        $student = User::factory()->student()->inProgress()->create();
        $coach = User::factory()->coach()->create();
        $later = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(5)->startOfHour(),
        ]);
        $sooner = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create([
            'scheduled_at' => now()->addDays(2)->startOfHour(),
        ]);
        $completed = Meeting::factory()->completed()->forCoach($coach)->forStudent($student)->create();

        $result = app(IndexAction::class)($student, 'all');

        $this->assertSame(
            [$later->id, $sooner->id, $completed->id],
            $result['meetings']->pluck('id')->all(),
        );
    }
}
