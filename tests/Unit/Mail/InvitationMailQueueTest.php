<?php

declare(strict_types=1);

namespace Tests\Unit\Mail;

use App\Jobs\SendBusinessNotification;
use App\Mail\InvitationMail;
use App\Models\Invitation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 招待メールのキュー設定(確定後に積む・再試行の回数と間隔)。
 */
class InvitationMailQueueTest extends TestCase
{
    use RefreshDatabase;

    public function test_is_queued_after_commit_with_the_same_retry_policy_as_notifications(): void
    {
        $mail = new InvitationMail(Invitation::factory()->pending()->create());

        $this->assertTrue($mail->afterCommit);
        $this->assertSame(4, $mail->tries);
        $this->assertSame(SendBusinessNotification::BACKOFF, $mail->backoff);
    }
}
