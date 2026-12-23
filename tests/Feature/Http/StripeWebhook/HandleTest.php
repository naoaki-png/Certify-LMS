<?php

declare(strict_types=1);

namespace Tests\Feature\Http\StripeWebhook;

use App\Enums\PaymentStatus;
use App\Models\MeetingPack;
use App\Models\MeetingQuotaTransaction;
use App\Models\Payment;
use App\Models\User;
use App\Services\MeetingQuotaService;
use App\UseCases\MeetingQuota\PurchaseQuotaAction;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Group;
use Tests\Support\SignsStripeWebhooks;
use Tests\TestCase;

#[Group('external')]
class HandleTest extends TestCase
{
    use RefreshDatabase;
    use SignsStripeWebhooks;

    private function payload(string $type, string $sessionId, string $paymentStatus = 'paid'): string
    {
        return (string) json_encode([
            'id' => 'evt_test',
            'object' => 'event',
            'type' => $type,
            'data' => ['object' => [
                'id' => $sessionId,
                'object' => 'checkout.session',
                'payment_status' => $paymentStatus,
                'payment_intent' => 'pi_test_1',
            ]],
        ]);
    }

    private function send(string $payload, ?string $signature): TestResponse
    {
        $headers = ['CONTENT_TYPE' => 'application/json'];
        if ($signature !== null) {
            $headers['HTTP_STRIPE_SIGNATURE'] = $signature;
        }

        return $this->call('POST', '/webhooks/stripe', [], [], [], $headers, $payload);
    }

    private function sendSigned(string $type, string $sessionId, string $paymentStatus = 'paid'): TestResponse
    {
        $payload = $this->payload($type, $sessionId, $paymentStatus);

        return $this->send($payload, $this->stripeSignature($payload));
    }

    private function pendingPayment(int $quantity = 5): Payment
    {
        return Payment::factory()->pending()->create([
            'user_id' => User::factory()->student()->inProgress(),
            'quantity' => $quantity,
        ]);
    }

    private function remaining(Payment $payment): int
    {
        return app(MeetingQuotaService::class)->remaining($payment->user()->first());
    }

    public function test_completed_event_adds_quota_and_records_history(): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment);

        $this->sendSigned('checkout.session.completed', $payment->stripe_checkout_session_id)->assertOk();

        $payment->refresh();
        $this->assertSame(PaymentStatus::Succeeded, $payment->status);
        $this->assertSame('pi_test_1', $payment->stripe_payment_intent_id);
        $this->assertNotNull($payment->paid_at);
        $this->assertSame($before + 5, $this->remaining($payment));
        $this->assertDatabaseHas('meeting_quota_transactions', [
            'user_id' => $payment->user_id, 'type' => 'purchased', 'amount' => 5, 'related_payment_id' => $payment->id,
        ]);
        $this->actingAs($payment->user)->get(route('meeting-quota.history'))->assertOk()->assertSee($payment->meetingPack->name);
    }

    public function test_duplicate_events_add_quota_only_once(): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment);

        $this->sendSigned('checkout.session.completed', $payment->stripe_checkout_session_id)->assertOk();
        $this->sendSigned('checkout.session.completed', $payment->stripe_checkout_session_id)->assertOk();
        $this->sendSigned('checkout.session.async_payment_succeeded', $payment->stripe_checkout_session_id)->assertOk();

        $this->assertSame($before + 5, $this->remaining($payment));
        $this->assertDatabaseCount('meeting_quota_transactions', 1);
    }

    public function test_database_rejects_second_grant_for_the_same_payment(): void
    {
        $payment = Payment::factory()->succeeded()->create();
        app(PurchaseQuotaAction::class)($payment);

        $this->expectException(QueryException::class);
        app(PurchaseQuotaAction::class)($payment);
    }

    public function test_quantity_at_purchase_is_used_even_if_pack_was_changed(): void
    {
        $pack = MeetingPack::factory()->published()->create(['meeting_count' => 5, 'price' => 12000]);
        $payment = Payment::factory()->forPack($pack)->pending()->create();
        $before = $this->remaining($payment);
        $pack->update(['meeting_count' => 1, 'price' => 99999]);

        $this->sendSigned('checkout.session.completed', $payment->stripe_checkout_session_id)->assertOk();

        $this->assertSame($before + 5, $this->remaining($payment));
        $this->assertSame(12000, $payment->fresh()->amount);
    }

    public function test_unpaid_completion_waits_for_async_payment(): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment);

        $this->sendSigned('checkout.session.completed', $payment->stripe_checkout_session_id, 'unpaid')->assertOk();
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertSame($before, $this->remaining($payment));

        $this->sendSigned('checkout.session.async_payment_succeeded', $payment->stripe_checkout_session_id)->assertOk();
        $this->assertSame(PaymentStatus::Succeeded, $payment->fresh()->status);
        $this->assertSame($before + 5, $this->remaining($payment));
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function failureEvents(): array
    {
        return [
            '決済失敗' => ['checkout.session.async_payment_failed'],
            '期限切れ' => ['checkout.session.expired'],
        ];
    }

    /**
     * @dataProvider failureEvents
     */
    public function test_failure_events_mark_failed_without_adding_quota(string $type): void
    {
        $payment = $this->pendingPayment();
        $before = $this->remaining($payment);

        $this->sendSigned($type, $payment->stripe_checkout_session_id, 'unpaid')->assertOk();

        $this->assertSame(PaymentStatus::Failed, $payment->fresh()->status);
        $this->assertSame($before, $this->remaining($payment));
    }

    /**
     * @dataProvider failureEvents
     */
    public function test_failure_events_do_not_change_succeeded_payment(string $type): void
    {
        $payment = Payment::factory()->succeeded()->create();

        $this->sendSigned($type, $payment->stripe_checkout_session_id, 'unpaid')->assertOk();

        $this->assertSame(PaymentStatus::Succeeded, $payment->fresh()->status);
    }

    public function test_unexpected_events_return_ok_and_change_nothing(): void
    {
        $payment = $this->pendingPayment();

        $this->sendSigned('customer.created', $payment->stripe_checkout_session_id)->assertOk();
        $this->sendSigned('checkout.session.completed', 'cs_test_unknown')->assertOk();

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    public function test_invalid_signatures_are_rejected_with_400(): void
    {
        $payment = $this->pendingPayment();
        $payload = $this->payload('checkout.session.completed', $payment->stripe_checkout_session_id);

        $this->send($payload, null)->assertStatus(400);
        $this->send($payload, 'broken')->assertStatus(400);
        $this->send($payload, $this->stripeSignature($payload, 'whsec_wrong'))->assertStatus(400);
        // 署名のあとで本文を書き換えた場合
        $this->send(str_replace('pi_test_1', 'pi_test_2', $payload), $this->stripeSignature($payload))->assertStatus(400);
        // 古い通知の使い回し
        $this->send($payload, $this->stripeSignature($payload, timestamp: time() - 3600))->assertStatus(400);
        // 署名は正しいが、本文が JSON でない場合
        $this->send('not json', $this->stripeSignature('not json'))->assertStatus(400);

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
        $this->assertDatabaseCount('meeting_quota_transactions', 0);
    }

    /**
     * Stripe の SDK は、送った時刻と今の差が 300 秒までなら受け付ける。SDK は時刻を固定できないため、数秒の余裕を取る。
     */
    #[DataProvider('signatureAges')]
    public function test_signature_timestamp_tolerance(int $offset, int $status, int $added): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment);
        $payload = $this->payload('checkout.session.completed', $payment->stripe_checkout_session_id);

        $this->send($payload, $this->stripeSignature($payload, timestamp: time() + $offset))->assertStatus($status);

        $this->assertSame($before + $added, $this->remaining($payment));
    }

    /**
     * @return array<string, array{int, int, int}>
     */
    public static function signatureAges(): array
    {
        return [
            '300 秒より少し新しい' => [-290, 200, 5],
            '300 秒より少し古い' => [-310, 400, 0],
            '未来の時刻で 300 秒以内' => [290, 200, 5],
            '未来の時刻で 300 秒を超える' => [310, 400, 0],
        ];
    }

    public function test_missing_webhook_secret_never_accepts_events(): void
    {
        config(['services.stripe.webhook_secret' => '']);
        $payment = $this->pendingPayment();
        $payload = $this->payload('checkout.session.completed', $payment->stripe_checkout_session_id);

        $this->send($payload, $this->stripeSignature($payload, ''))->assertStatus(500);

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
    }

    public function test_processing_failure_returns_500_and_rolls_back_so_retry_can_succeed(): void
    {
        $payment = $this->pendingPayment(5);
        $before = $this->remaining($payment);
        $broken = true;
        MeetingQuotaTransaction::creating(function () use (&$broken) {
            if ($broken) {
                throw new \RuntimeException('DB エラー');
            }
        });

        $this->sendSigned('checkout.session.completed', $payment->stripe_checkout_session_id)->assertStatus(500);
        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);

        $broken = false;
        $this->sendSigned('checkout.session.completed', $payment->stripe_checkout_session_id)->assertOk();
        $this->assertSame($before + 5, $this->remaining($payment));
    }
}
