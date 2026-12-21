<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Enums\MeetingPackStatus;
use App\Enums\UserRole;
use App\Enums\UserStatus;
use App\Models\MeetingPack;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Seeder;

/**
 * 追加面談の購入記録シーダー。
 *
 * - 固定の受講生: 完了 / 保留 / 失敗を 1 件ずつ(残面談回数に足されるのは完了の分だけ)
 * - 面談残数 0 の受講生: 失敗だけ(残数 0 のまま)
 * - デモ受講生: 完了 / 保留 / 失敗を順番に。完了のうち 1 件は、販売終了したパックを旧価格で購入した記録
 *
 * 依存: UserSeeder → MeetingPackSeeder の後に走る前提。
 */
final class PaymentSeeder extends Seeder
{
    public function run(): void
    {
        $packs = MeetingPack::query()->published()->ordered()->get();

        if ($packs->isEmpty()) {
            $this->command?->warn('PaymentSeeder: 公開中の面談パックがありません。先に MeetingPackSeeder を実行してください。');

            return;
        }

        $student = User::query()->where('email', 'student@certify-lms.test')->first();
        if ($student !== null) {
            $this->succeeded($student, $packs->first(), now()->subDays(10));
            $this->unpaid($student, $packs->last(), 'failed', now()->subDays(5));
            $this->unpaid($student, $packs->first(), 'pending', now()->subHours(2));
        }

        $noQuota = User::query()->where('email', 'student-noquota@certify-lms.test')->first();
        if ($noQuota !== null) {
            $this->unpaid($noQuota, $packs->first(), 'failed', now()->subDays(3));
        }

        $this->seedDemoStudents($packs->first());
    }

    private function seedDemoStudents(MeetingPack $pack): void
    {
        $archived = MeetingPack::query()->where('status', MeetingPackStatus::Archived->value)->ordered()->first();

        $students = User::query()
            ->where('role', UserRole::Student->value)
            ->where('status', UserStatus::InProgress->value)
            ->whereNotIn('email', ['student@certify-lms.test', 'student-noquota@certify-lms.test'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->take(4)
            ->get();

        foreach ($students as $i => $student) {
            match ($i) {
                0 => $this->succeeded($student, $pack, now()->subDays(7)),
                1 => $this->unpaid($student, $pack, 'pending', now()->subHours(5)),
                2 => $this->unpaid($student, $pack, 'failed', now()->subDays(4)),
                default => $this->succeeded($student, $archived ?? $pack, now()->subDays(60), amount: 38000),
            };
        }
    }

    private function succeeded(User $student, MeetingPack $pack, Carbon $paidAt, ?int $amount = null): void
    {
        $payment = Payment::factory()->forPack($pack)->succeeded()->create([
            'user_id' => $student->id,
            'amount' => $amount ?? $pack->price,
            'paid_at' => $paidAt,
            'created_at' => $paidAt->copy()->subMinutes(3),
            'updated_at' => $paidAt,
        ]);

        MeetingQuotaTransaction::factory()->purchased($payment->quantity, $payment->id)->create([
            'user_id' => $student->id,
            'occurred_at' => $paidAt,
        ]);
    }

    /**
     * @param 'pending'|'failed' $state
     */
    private function unpaid(User $student, MeetingPack $pack, string $state, Carbon $createdAt): void
    {
        Payment::factory()->forPack($pack)->{$state}()->create([
            'user_id' => $student->id,
            'created_at' => $createdAt,
            'updated_at' => $createdAt,
        ]);
    }
}
