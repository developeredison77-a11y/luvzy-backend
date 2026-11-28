<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\CreateSupportRequestRequest;
use App\Http\Requests\Api\SendSupportMessageRequest;
use App\Models\User;
use App\Services\Support\SupportChatService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The signed-in member's own contact requests, addressed by reference (SR-XXXXXXXX). Lookups are scoped to the member, so anyone else's reference returns 404. */
final class SupportChatController extends Controller
{
    public function __construct(private readonly SupportChatService $support) {}

    public function index(Request $request): JsonResponse
    {
        return response()->json(['data' => $this->support->memberRequests($this->member($request))]);
    }

    public function store(CreateSupportRequestRequest $request): JsonResponse
    {
        $created = $this->support->createRequest($this->member($request), (string) $request->validated('subject'), (string) $request->validated('message'), (string) $request->validated('topic'));

        return response()->json(['data' => $this->support->memberThread($created)], 201);
    }

    public function show(Request $request, string $supportRequest): JsonResponse
    {
        return response()->json(['data' => $this->support->memberThread($this->support->ownedRequest($this->member($request), $supportRequest))]);
    }

    public function send(SendSupportMessageRequest $request, string $supportRequest): JsonResponse
    {
        $member = $this->member($request);
        $message = $this->support->sendFromMember($member, $this->support->ownedRequest($member, $supportRequest), (string) $request->validated('body'));

        return response()->json(['data' => $this->support->forMember($message)], 201);
    }

    public function read(Request $request, string $supportRequest): JsonResponse
    {
        $member = $this->member($request);

        return response()->json(['read_count' => $this->support->markReadByMember($member, $this->support->ownedRequest($member, $supportRequest))]);
    }

    private function member(Request $request): User
    {
        $user = $request->user();
        abort_unless($user instanceof User, 401);

        return $user;
    }
}
