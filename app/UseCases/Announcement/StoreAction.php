<?php

declare(strict_types=1);

namespace App\UseCases\Announcement;

use App\Enums\AnnouncementTargetType;
use App\Enums\EnrollmentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\User;
use App\Services\Notification\NotificationService;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * お知らせを配信する。履歴を確定させてから送るので、送信の失敗で履歴は消えない。
 */
class StoreAction
{
    /** 同じ管理者による同じ内容の再送信を受け付けない秒数(ボタンの二度押し対策)。 */
    private const DUPLICATE_GUARD_SECONDS = 60;

    public function __construct(private readonly NotificationService $notifications) {}

    /**
     * @param array<string, mixed> $attributes
     *
     * @return Announcement|null 直前と同じ内容のため配信しなかった場合は null
     */
    public function __invoke(User $admin, array $attributes): ?Announcement
    {
        $key = 'announcement.dispatch:'.hash('sha256', json_encode([
            $admin->id,
            $attributes['title'],
            $attributes['body'],
            $attributes['target_type'],
            $attributes['target_certification_id'] ?? null,
            $attributes['target_user_id'] ?? null,
        ], JSON_THROW_ON_ERROR));

        // Cache::add は「無ければ書く」を一度の操作で行うので、同時に届いた送信も片方だけが通る。
        if (! Cache::add($key, true, self::DUPLICATE_GUARD_SECONDS)) {
            return null;
        }

        try {
            $announcement = DB::transaction(function () use ($admin, $attributes): Announcement {
                $announcement = new Announcement($attributes);
                $announcement->created_by_user_id = $admin->id;
                $announcement->dispatched_at = now();
                $announcement->save();

                return $announcement;
            });
        } catch (Throwable $e) {
            // 保存できなかったときは、やり直せるようにする。
            Cache::forget($key);

            throw $e;
        }

        $announcement->dispatched_count = $this->notifications->announcementDispatched(
            $announcement,
            $this->recipients($announcement),
            $admin,
        );
        $announcement->save();

        return $announcement;
    }

    /**
     * 配信先は、どの種類でも「受講中」の受講生だけ。
     *
     * @return Collection<int, User>
     */
    private function recipients(Announcement $announcement): Collection
    {
        $query = User::query()
            ->where('role', UserRole::Student)
            ->where('status', UserStatus::InProgress);

        match ($announcement->target_type) {
            AnnouncementTargetType::AllStudents => null,
            AnnouncementTargetType::Certification => $query->whereHas('enrollments', fn ($q) => $q
                ->where('certification_id', $announcement->target_certification_id)
                ->where('status', EnrollmentStatus::Learning)),
            AnnouncementTargetType::User => $query->whereKey($announcement->target_user_id),
        };

        return $query->get();
    }
}
