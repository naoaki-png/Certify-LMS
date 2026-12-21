<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\MeetingQuota\CheckoutRequest;
use App\Models\MeetingPack;
use App\UseCases\MeetingQuotaCheckout\CreateAction;
use App\UseCases\MeetingQuotaCheckout\SelectAction;
use App\UseCases\MeetingQuotaCheckout\SuccessAction;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 受講生の追加面談購入 Controller。支払いは Stripe の決済画面に任せる。
 */
class MeetingQuotaCheckoutController extends Controller
{
    public function select(SelectAction $action): View
    {
        return view('meeting-quota.checkout-select', ['plans' => $action()]);
    }

    public function create(CheckoutRequest $request, CreateAction $action): RedirectResponse
    {
        $pack = MeetingPack::query()->findOrFail($request->validated('meeting_pack_id'));

        return redirect()->away($action($request->user(), $pack));
    }

    /**
     * 決済画面からの戻り先。URL は誰でも開けるため表示だけを行い、残面談回数は加算しない。
     */
    public function success(Request $request, SuccessAction $action): View
    {
        $sessionId = $request->query('session_id');

        return view('meeting-quota.success', [
            'payment' => $action($request->user(), is_string($sessionId) ? $sessionId : null),
        ]);
    }
}
