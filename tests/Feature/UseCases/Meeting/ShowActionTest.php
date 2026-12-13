<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Models\Meeting;
use App\Models\User;
use App\UseCases\Meeting\ShowAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ShowActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_loads_relations_used_by_detail_view(): void
    {
        $coach = User::factory()->coach()->create();
        $student = User::factory()->student()->inProgress()->create();
        $meeting = Meeting::factory()->reserved()->forCoach($coach)->forStudent($student)->create();

        $result = app(ShowAction::class)(Meeting::query()->findOrFail($meeting->id));

        $this->assertSame($meeting->id, $result->id);
        foreach (['enrollment', 'coach', 'student', 'canceledBy', 'meetingMemo'] as $relation) {
            $this->assertTrue($result->relationLoaded($relation), "{$relation} が読み込まれていない");
        }
        $this->assertTrue($result->enrollment->relationLoaded('certification'));
    }
}
