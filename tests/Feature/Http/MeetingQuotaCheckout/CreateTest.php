<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingQuotaCheckout;

use App\Enums\PaymentStatus;
use App\Exceptions\Payment\StripeCheckoutException;
use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\Services\Contracts\StripeCheckoutClientContract;
use App\Services\MeetingQuotaService;
use App\Services\Stripe\CheckoutSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Group;
use Tests\TestCase;

#[Group('external')]
class CreateTest extends TestCase
{
    use RefreshDatabase;

    private const CHECKOUT_URL = 'https://checkout.stripe.test/pay/cs_test_new';

    private function student(): User
    {
        return User::factory()->student()->inProgress()->create();
    }

    public function test_creates_pending_payment_and_redirects_to_stripe(): void
    {
        $student = $this->student();
        $pack = MeetingPack::factory()->published()->create(['meeting_count' => 5, 'price' => 12000]);
        $remaining = app(MeetingQuotaService::class)->remaining($student);

        $this->mock(StripeCheckoutClientContract::class)
            ->shouldReceive('createSession')->once()
            ->withArgs(fn (Payment $payment, string $success, string $cancel) => $payment->status === PaymentStatus::Pending
                && $payment->amount === 12000
                && $success === route('meeting-quota.success').'?session_id={CHECKOUT_SESSION_ID}'
                && $cancel === route('meeting-quota.checkout.select'))
            ->andReturn(new CheckoutSession('cs_test_new', self::CHECKOUT_URL));

        $this->actingAs($student)
            ->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])
            ->assertRedirect(self::CHECKOUT_URL);

        $this->assertDatabaseHas('payments', [
            'user_id' => $student->id,
            'meeting_pack_id' => $pack->id,
            'amount' => 12000,
            'quantity' => 5,
            'status' => 'pending',
            'stripe_checkout_session_id' => 'cs_test_new',
            'paid_at' => null,
        ]);
        $this->assertSame($remaining, app(MeetingQuotaService::class)->remaining($student));
    }

    public function test_amount_and_quantity_from_request_are_ignored(): void
    {
        $pack = MeetingPack::factory()->published()->create(['meeting_count' => 1, 'price' => 3000]);
        $this->mock(StripeCheckoutClientContract::class)
            ->shouldReceive('createSession')->andReturn(new CheckoutSession('cs_test_new', self::CHECKOUT_URL));

        $this->actingAs($this->student())->post(route('meeting-quota.checkout.create'), [
            'meeting_pack_id' => $pack->id, 'amount' => 1, 'price' => 1, 'quantity' => 100,
        ]);

        $this->assertDatabaseHas('payments', ['amount' => 3000, 'quantity' => 1]);
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function unpublishedStatuses(): array
    {
        return ['draft' => ['draft'], 'archived' => ['archived']];
    }

    /**
     * @dataProvider unpublishedStatuses
     */
    public function test_unpublished_pack_is_rejected_with_422(string $status): void
    {
        $this->mock(StripeCheckoutClientContract::class)->shouldNotReceive('createSession');
        $student = $this->student();
        $pack = MeetingPack::factory()->create(['status' => $status]);

        $this->actingAs($student)
            ->postJson(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])
            ->assertStatus(422);

        // 画面からの操作では、元の画面に戻して理由を出す
        $this->actingAs($student)->from(route('meeting-quota.checkout.select'))
            ->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])
            ->assertRedirect(route('meeting-quota.checkout.select'))
            ->assertSessionHas('error', 'この面談パックは現在購入できません。');

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_unknown_or_missing_pack_is_a_validation_error(): void
    {
        $student = $this->student();

        $this->actingAs($student)->postJson(route('meeting-quota.checkout.create'), ['meeting_pack_id' => 'unknown'])
            ->assertStatus(422)->assertJsonValidationErrors('meeting_pack_id');
        $this->actingAs($student)->postJson(route('meeting-quota.checkout.create'))
            ->assertStatus(422)->assertJsonValidationErrors('meeting_pack_id');
    }

    public function test_marks_payment_failed_and_shows_reason_when_stripe_is_unavailable(): void
    {
        $student = $this->student();
        $pack = MeetingPack::factory()->published()->create();
        $this->mock(StripeCheckoutClientContract::class)
            ->shouldReceive('createSession')->andThrow(new StripeCheckoutException('timeout'));

        $this->actingAs($student)
            ->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])
            ->assertRedirect(route('meeting-quota.checkout.select'))
            ->assertSessionHas('error');

        $this->assertDatabaseHas('payments', ['status' => 'failed', 'stripe_checkout_session_id' => null]);

        $this->actingAs($student)
            ->postJson(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])
            ->assertStatus(503);
    }

    public function test_missing_secret_does_not_cause_500(): void
    {
        config(['services.stripe.secret' => null]);
        $pack = MeetingPack::factory()->published()->create();

        $this->actingAs($this->student())
            ->postJson(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])
            ->assertStatus(503);
    }
}
