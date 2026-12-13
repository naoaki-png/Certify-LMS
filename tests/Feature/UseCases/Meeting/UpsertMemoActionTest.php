<?php

declare(strict_types=1);

namespace Tests\Feature\UseCases\Meeting;

use App\Exceptions\Mentoring\MeetingStatusTransitionException;
use App\Models\Meeting;
use App\Models\MeetingMemo;
use App\UseCases\Meeting\UpsertMemoAction;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UpsertMemoActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_creates_memo_then_overwrites_it(): void
    {
        $meeting = Meeting::factory()->completed()->create();

        app(UpsertMemoAction::class)($meeting, '初回のメモ');
        $memo = app(UpsertMemoAction::class)($meeting, '書き直したメモ');

        $this->assertSame('書き直したメモ', $memo->body);
        $this->assertSame(1, MeetingMemo::query()->where('meeting_id', $meeting->id)->count());
    }

    public function test_allows_memo_on_reserved_meeting(): void
    {
        $meeting = Meeting::factory()->reserved()->create();

        $memo = app(UpsertMemoAction::class)($meeting, '事前のメモ');

        $this->assertSame($meeting->id, $memo->meeting_id);
    }

    public function test_rejects_canceled_meeting(): void
    {
        $meeting = Meeting::factory()->canceled()->create();

        try {
            app(UpsertMemoAction::class)($meeting, '残せないメモ');
            $this->fail('MeetingStatusTransitionException が投げられなかった');
        } catch (MeetingStatusTransitionException) {
            // 期待どおり
        }

        $this->assertDatabaseMissing('meeting_memos', ['meeting_id' => $meeting->id]);
    }
}
