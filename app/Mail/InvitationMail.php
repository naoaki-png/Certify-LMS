<?php

declare(strict_types=1);

namespace App\Mail;

use App\Jobs\SendBusinessNotification;
use App\Models\Invitation;
use App\Services\InvitationTokenService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * 招待メール。キューに積み、招待の発行(トランザクション)が確定した後に送る。
 * 一時的な失敗は、業務通知と同じ間隔で再試行し、上限を超えたら失敗ジョブとして記録する。
 */
class InvitationMail extends Mailable implements ShouldQueue
{
    use Queueable, SerializesModels;

    /** 最初の 1 回を含めた実行回数の上限(最初の 1 回 + 再試行 3 回)。 */
    public int $tries = 4;

    /** @var array<int, int> 再試行までの待ち時間(秒) */
    public array $backoff = SendBusinessNotification::BACKOFF;

    public function __construct(public Invitation $invitation)
    {
        $this->afterCommit();
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            to: [$this->invitation->email],
            subject: 'Certify LMS への招待',
        );
    }

    public function content(): Content
    {
        $url = app(InvitationTokenService::class)->generateUrl($this->invitation);

        return new Content(
            markdown: 'emails.invitation',
            with: [
                'invitation' => $this->invitation,
                'invitedBy' => $this->invitation->invitedBy,
                'roleLabel' => $this->invitation->role->label(),
                'expiresAt' => $this->invitation->expires_at,
                'url' => $url,
            ],
        );
    }
}
