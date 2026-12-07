<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\AnnouncementTargetType;
use App\Enums\EnrollmentStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\Announcement;
use App\Models\User;
use App\Notifications\AdminAnnouncement;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * 配信対象の 3 種類のお知らせと、受講生側のアプリ内通知を投入する(メールは送らない)。
 * NotificationSeeder は通知を持つユーザーを飛ばすので、その後に実行する。
 */
class AnnouncementSeeder extends Seeder
{
    public function run(): void
    {
        $admin = User::query()->where('role', UserRole::Admin)->first();
        $student = User::query()->where('email', 'student@certify-lms.test')->first();
        $enrollment = $student?->enrollments()->where('status', EnrollmentStatus::Learning)->first();

        if ($admin === null || $student === null || $enrollment === null || Announcement::query()->exists()) {
            return;
        }

        $students = User::query()
            ->where('role', UserRole::Student)
            ->where('status', UserStatus::InProgress);

        $this->dispatch($admin, [
            'title' => '年末年始の運営休止について',
            'body' => "12/29 から 1/3 まで運営を休止します。\nお問い合わせへの返信は 1/4 以降になります。",
            'target_type' => AnnouncementTargetType::AllStudents,
        ], (clone $students)->get(), 14);

        $this->dispatch($admin, [
            'title' => '模擬試験を追加しました',
            'body' => "受講中の資格に模擬試験を追加しました。\n学習の仕上げに活用してください。",
            'target_type' => AnnouncementTargetType::Certification,
            'target_certification_id' => $enrollment->certification_id,
        ], (clone $students)->whereHas('enrollments', fn ($q) => $q
            ->where('certification_id', $enrollment->certification_id)
            ->where('status', EnrollmentStatus::Learning))->get(), 7);

        $this->dispatch($admin, [
            'title' => '面談のご案内',
            'body' => '学習の進め方について相談したい場合は、面談を予約してください。',
            'target_type' => AnnouncementTargetType::User,
            'target_user_id' => $student->id,
        ], (clone $students)->whereKey($student->id)->get(), 1);
    }

    /**
     * @param array<string, mixed> $attributes
     * @param Collection<int, User> $recipients
     */
    private function dispatch(User $admin, array $attributes, $recipients, int $daysAgo): void
    {
        $announcement = new Announcement($attributes);
        $announcement->created_by_user_id = $admin->id;
        $announcement->dispatched_at = now()->subDays($daysAgo);
        $announcement->dispatched_count = $recipients->count();
        $announcement->save();

        $notification = new AdminAnnouncement($announcement);

        foreach ($recipients as $recipient) {
            $notification->id = (string) Str::ulid();

            $recipient->notifications()->create([
                'id' => $notification->id,
                'type' => AdminAnnouncement::class,
                'data' => $notification->toArray($recipient),
                'created_at' => $announcement->dispatched_at,
                'updated_at' => $announcement->dispatched_at,
            ]);
        }
    }
}
