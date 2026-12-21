<?php

declare(strict_types=1);

namespace Tests\Feature\Http\MeetingQuotaCheckout;

use App\Models\MeetingPack;
use App\Models\Payment;
use App\Models\User;
use App\Services\Contracts\StripeCheckoutClientContract;
use App\Services\MeetingQuotaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * 購入画面・完了画面の表示と、購入動線全体の権限。
 */
class PageTest extends TestCase
{
    use RefreshDatabase;

    private function student(): User
    {
        return User::factory()->student()->inProgress()->create();
    }

    public function test_select_shows_only_published_packs_in_order(): void
    {
        MeetingPack::factory()->published()->create(['name' => 'あとのパック', 'sort_order' => 20]);
        MeetingPack::factory()->published()->create(['name' => '先のパック', 'sort_order' => 10]);
        MeetingPack::factory()->draft()->create(['name' => '下書きのパック']);
        MeetingPack::factory()->archived()->create(['name' => '終了したパック']);

        $this->actingAs($this->student())->get(route('meeting-quota.checkout.select'))
            ->assertOk()
            ->assertSeeInOrder(['先のパック', 'あとのパック'])
            ->assertDontSee('下書きのパック')
            ->assertDontSee('終了したパック');
    }

    public function test_select_shows_empty_state_without_published_packs(): void
    {
        $this->actingAs($this->student())->get(route('meeting-quota.checkout.select'))
            ->assertOk()->assertSee('現在ご購入いただける面談パックはありません');
    }

    public function test_success_shows_own_payment_without_adding_quota(): void
    {
        $student = $this->student();
        $payment = Payment::factory()->pending()->create(['user_id' => $student->id, 'amount' => 12000]);
        $remaining = app(MeetingQuotaService::class)->remaining($student);
        $url = route('meeting-quota.success', ['session_id' => $payment->stripe_checkout_session_id]);

        $this->actingAs($student)->get($url)->assertOk()->assertSee('¥12,000')->assertSee('保留');
        $this->actingAs($student)->get($url)->assertOk();

        $this->assertSame($remaining, app(MeetingQuotaService::class)->remaining($student));
        $this->assertSame('pending', $payment->fresh()->status->value);
    }

    public function test_success_does_not_show_other_students_payment(): void
    {
        $payment = Payment::factory()->succeeded()->create(['amount' => 98765]);
        $student = $this->student();

        foreach ([['session_id' => $payment->stripe_checkout_session_id], ['session_id' => 'unknown'], ['session_id' => ['x']], []] as $query) {
            $this->actingAs($student)->get(route('meeting-quota.success', $query))
                ->assertOk()->assertDontSee('98,765')->assertViewHas('payment', null);
        }
    }

    public function test_coach_admin_and_non_learning_student_get_403(): void
    {
        $this->mock(StripeCheckoutClientContract::class)->shouldNotReceive('createSession');
        $pack = MeetingPack::factory()->published()->create();
        $users = [
            User::factory()->coach()->create(),
            User::factory()->admin()->create(),
            User::factory()->student()->graduated()->create(),
        ];

        foreach ($users as $user) {
            $this->actingAs($user)->get(route('meeting-quota.checkout.select'))->assertForbidden();
            $this->actingAs($user)->get(route('meeting-quota.success'))->assertForbidden();
            $this->actingAs($user)->post(route('meeting-quota.checkout.create'), ['meeting_pack_id' => $pack->id])->assertForbidden();
        }

        $this->assertDatabaseCount('payments', 0);
    }

    public function test_guest_is_redirected_to_login(): void
    {
        $this->get(route('meeting-quota.checkout.select'))->assertRedirect(route('login'));
        $this->post(route('meeting-quota.checkout.create'))->assertRedirect(route('login'));
    }

    public function test_admin_pack_detail_lists_payments(): void
    {
        $pack = MeetingPack::factory()->published()->create();
        $buyer = User::factory()->student()->create(['name' => '購入した受講生']);
        Payment::factory()->forPack($pack)->succeeded()->create(['user_id' => $buyer->id]);
        Payment::factory()->forPack($pack)->count(21)->failed()->create(['created_at' => now()->subDay()]);

        $response = $this->actingAs(User::factory()->admin()->create())
            ->get(route('admin.meeting-packs.show', $pack))
            ->assertOk()->assertSee('購入した受講生')->assertSee('失敗');

        $this->assertCount(20, $response->viewData('plan')->payments);
    }
}
