<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\OpenChatConversationRequest;
use App\Http\Requests\Api\PurchaseChatExtensionRequest;
use App\Http\Requests\Api\SendChatMessageRequest;
use App\Models\ChatConversation;
use App\Models\User;
use App\Services\ChatMessagingService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

final class ChatController extends Controller
{
    public function unreadCount(Request $request, ChatMessagingService $chat): JsonResponse
    {
        return response()->json(['unread_count' => $chat->unreadCount($request->user())]);
    }

    public function index(Request $request, ChatMessagingService $chat): JsonResponse
    {
        $validated = $request->validate([
            'search' => ['sometimes', 'nullable', 'string', 'max:100'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);

        return response()->json($chat->conversations($request->user(), $validated['search'] ?? '', (int) ($validated['per_page'] ?? 20)));
    }

    public function open(OpenChatConversationRequest $request, ChatMessagingService $chat): JsonResponse
    {
        $participantId = $request->validated('participant_id')
            ?? User::findByHandle((string) $request->validated('participant'))?->getKey()
            ?? abort(404);

        return response()->json(['data' => $chat->open($request->user(), (int) $participantId)]);
    }

    public function show(ChatConversation $conversation, Request $request, ChatMessagingService $chat): JsonResponse
    {
        return response()->json(['data' => $chat->details($conversation, $request->user())]);
    }

    public function messages(ChatConversation $conversation, Request $request, ChatMessagingService $chat): JsonResponse
    {
        $validated = $request->validate([
            'after_id' => ['sometimes', 'integer', 'min:0'],
            'before_id' => ['sometimes', 'integer', 'min:1', 'prohibited_with:after_id'],
            'limit' => ['sometimes', 'integer', 'min:1', 'max:100'],
        ]);

        return response()->json($chat->messages(
            $conversation,
            $request->user(),
            isset($validated['after_id']) ? (int) $validated['after_id'] : null,
            isset($validated['before_id']) ? (int) $validated['before_id'] : null,
            (int) ($validated['limit'] ?? 50),
        ));
    }

    public function send(SendChatMessageRequest $request, ChatConversation $conversation, ChatMessagingService $chat): JsonResponse
    {
        $validated = $request->validated();

        return response()->json(['data' => $chat->send($conversation, $request->user(), $validated['body'], $validated['idempotency_key'], isset($validated['expected_package_coins']) ? (int) $validated['expected_package_coins'] : null)], 201);
    }

    public function read(ChatConversation $conversation, Request $request, ChatMessagingService $chat): JsonResponse
    {
        $validated = $request->validate(['through_id' => ['sometimes', 'integer', 'min:1']]);
        $count = $chat->markRead($conversation, $request->user(), isset($validated['through_id']) ? (int) $validated['through_id'] : null);

        return response()->json(['read_count' => $count]);
    }

    public function block(ChatConversation $conversation, Request $request, ChatMessagingService $chat): JsonResponse
    {
        $validated = $request->validate(['scope' => ['required', 'string', 'in:chat,all']]);
        $result = $chat->block($conversation, $request->user(), $validated['scope']);

        return response()->json(isset($result['blocked']) ? $result : ['data' => $result]);
    }

    public function unblock(ChatConversation $conversation, Request $request, ChatMessagingService $chat): JsonResponse
    {
        $result = $chat->unblock($conversation, $request->user());

        return response()->json(isset($result['blocked']) ? $result : ['data' => $result]);
    }

    public function purchaseExtension(PurchaseChatExtensionRequest $request, ChatConversation $conversation, ChatMessagingService $chat): JsonResponse
    {
        return response()->json([
            'message' => __('chat.api.package_ready'),
            'data' => $chat->purchaseExtension($conversation, $request->user(), $request->validated('idempotency_key'), $request->has('expected_coins') ? (int) $request->validated('expected_coins') : null),
        ]);
    }
}
