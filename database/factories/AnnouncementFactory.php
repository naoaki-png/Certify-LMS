<?php

declare(strict_types=1);

namespace Database\Factories;

use App\Enums\AnnouncementTargetType;
use App\Models\Announcement;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Announcement>
 */
class AnnouncementFactory extends Factory
{
    protected $model = Announcement::class;

    /**
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'title' => '運営からのお知らせ',
            'body' => 'お知らせの本文です。',
            'target_type' => AnnouncementTargetType::AllStudents,
            'created_by_user_id' => User::factory()->admin(),
            'dispatched_count' => 1,
            'dispatched_at' => now(),
        ];
    }
}
