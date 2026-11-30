<?php

namespace App\Http\Controllers\Api\V1\PublicCatalog;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\V1\PublicCatalog\AssistantChatRequest;
use App\Services\AI\AIChatService;
use Illuminate\Http\JsonResponse;

class AssistantChatController extends Controller
{
    public function __invoke(AssistantChatRequest $request, AIChatService $chatService): JsonResponse
    {
        $validated = $request->validated();

        $result = $chatService->chat(
            message: (string) $validated['message'],
            interactionId: $validated['interaction_id'] ?? null,
            sessionToken: $validated['session_token'] ?? null,
        );

        return response()->json([
            'data' => $result,
        ]);
    }
}
