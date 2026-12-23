<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Enums\AiChatMessageStatus;
use App\Http\Requests\AiChat\StoreConversationRequest;
use App\Http\Requests\AiChat\UpdateConversationRequest;
use App\Http\Resources\AiChatConversationResource;
use App\Http\Resources\AiChatMessageResource;
use App\Models\AiChatConversation;
use App\UseCases\AiChat\DestroyAction;
use App\UseCases\AiChat\IndexAction;
use App\UseCases\AiChat\ShowAction;
use App\UseCases\AiChat\StoreAction;
use App\UseCases\AiChat\UpdateAction;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

/**
 * 受講生の AI 相談の会話 Controller。フル画面には HTML を、ウィジェットには JSON を返す。
 */
class AiChatConversationController extends Controller
{
    /**
     * 最後の会話をすぐ再開できるよう、履歴があればその画面へ移す。
     */
    public function index(Request $request, IndexAction $action): View|RedirectResponse
    {
        $conversation = $action($request->user());

        return $conversation === null
            ? view('ai-chat.empty-state')
            // 送信上限などのお知らせを、移った先の画面で表示する
            : tap(redirect()->route('ai-chat.conversations.show', $conversation), fn () => $request->session()->reflash());
    }

    public function store(StoreConversationRequest $request, StoreAction $action): JsonResponse|RedirectResponse
    {
        $conversation = $action($request->user(), $request->validated('section_id'), $request->validated('message'));

        if ($request->expectsJson()) {
            return response()->json(
                ['conversation' => new AiChatConversationResource($conversation)],
                $conversation->wasRecentlyCreated ? 201 : 200,
            );
        }

        return redirect()->route('ai-chat.conversations.show', $conversation);
    }

    public function show(Request $request, AiChatConversation $conversation, ShowAction $action): View|JsonResponse
    {
        $this->authorize('view', $conversation);
        $conversation = $action($conversation);

        if ($request->expectsJson()) {
            return response()->json([
                'conversation' => new AiChatConversationResource($conversation),
                // 応答待ちは本文が空なので、ウィジェットの履歴には出さない
                'messages' => AiChatMessageResource::collection(
                    $conversation->messages->where('status', '!==', AiChatMessageStatus::Pending)->values(),
                ),
            ]);
        }

        return view('ai-chat.show', ['conversation' => $conversation]);
    }

    public function update(UpdateConversationRequest $request, AiChatConversation $conversation, UpdateAction $action): RedirectResponse
    {
        $action($conversation, $request->validated('title'));

        return redirect()->route('ai-chat.conversations.show', $conversation)->with('success', 'タイトルを変更しました。');
    }

    public function destroy(AiChatConversation $conversation, DestroyAction $action): RedirectResponse
    {
        $this->authorize('delete', $conversation);
        $action($conversation);

        return redirect()->route('ai-chat.index')->with('success', '会話を削除しました。');
    }
}
