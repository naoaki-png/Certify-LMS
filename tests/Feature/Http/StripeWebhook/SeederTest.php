<?php

declare(strict_types=1);

namespace Tests\Feature\Http\StripeWebhook;

use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Services\MeetingQuotaService;
use Database\Seeders\MeetingPackSeeder;
use Database\Seeders\PaymentSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_seeds_each_status_and_only_succeeded_payment_affects_quota(): void
    {
        User::factory()->admin()->create();
        $student = User::factory()->student()->inProgress()->create(['email' => 'student@certify-lms.test']);
        User::factory()->student()->inProgress()->count(4)->create();
        $before = app(MeetingQuotaService::class)->remaining($student);

        $this->seed([MeetingPackSeeder::class, PaymentSeeder::class]);

        $payments = Payment::query()->where('user_id', $student->id)->get();
        $this->assertEqualsCanonicalizing(['succeeded', 'pending', 'failed'], $payments->map(fn (Payment $p) => $p->status->value)->all());

        $succeeded = $payments->first(fn (Payment $p) => $p->status->value === 'succeeded');
        $this->assertSame($before + $succeeded->quantity, app(MeetingQuotaService::class)->remaining($student));
        $this->assertSame(Payment::query()->where('status', 'succeeded')->count(), MeetingQuotaTransaction::query()->count());
    }
}
