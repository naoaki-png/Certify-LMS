<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Requests\AiChat\StoreMessageRequest;
use App\Http\Resources\AiChatConversationResource;
use App\Http\Resources\AiChatMessageResource;
use App\Models\AiChatConversation;
use App\UseCases\AiChat\SendMessageAction;
use Illuminate\Http\JsonResponse;

/**
 * AI 相談の質問の送信 Controller。AI の回答を待ってから、質問と回答を JSON で返す。
 */
class AiChatMessageController extends Controller
{
    public function store(StoreMessageRequest $request, AiChatConversation $conversation, SendMessageAction $action): JsonResponse
    {
        $messages = $action($conversation, $request->validated('content'));

        return response()->json([
            'user_message' => new AiChatMessageResource($messages['user']),
            'assistant_message' => new AiChatMessageResource($messages['assistant']),
            'conversation' => new AiChatConversationResource($conversation),
        ], 201);
    }
}
