<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Calls\CallHistoryRequest;
use App\Http\Requests\Api\Calls\ClearCallHistoryRequest;
use App\Http\Requests\Api\Calls\CreateCallRequest;
use App\Http\Requests\Api\Calls\EndCallRequest;
use App\Http\Requests\Api\Calls\RandomMatchRequest;
use App\Models\CallSession;
use App\Models\User;
use App\Services\Calls\CallPayloadBuilder;
use App\Services\Calls\CallService;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Laravel\Sanctum\PersonalAccessToken;
use Throwable;

final class CallController extends Controller
{
    public function __construct(
        private readonly CallService $calls,
        private readonly CallPayloadBuilder $payloads,
        private readonly MemberWalletService $wallets,
    ) {}

    public function config(Request $request): JsonResponse
    {
        $config = $this->calls->config();
        // Calling is app-only: a website session is told calling is off and gets no Agora app id (start, accept and token also refuse it).
        if (! $request->user()?->currentAccessToken() instanceof PersonalAccessToken) {
            $config = [...$config, 'enabled' => false, 'app_id' => null];
        }

        return $this->json(['data' => $config]);
    }

    public function index(CallHistoryRequest $request): JsonResponse
    {
        $user = $request->user();
        $page = $this->calls->history($user, (int) $request->validated('per_page', 20));
        $balance = $this->wallets->balance($user);
        $peers = $page->getCollection()->map(fn (CallSession $call) => (int) $call->caller_id === (int) $user->getKey() ? $call->callee : $call->caller);
        // One block query serves both the "call again" options and every can_rate flag on the page.
        $blocked = $this->calls->blockedPeerIds($user, $peers->filter()->map(fn (User $peer): int => (int) $peer->getKey()));
        $callOptions = $this->calls->callOptionsFor($user, $peers, $blocked);

        return $this->json([
            'data' => $page->getCollection()->map(fn (CallSession $call): array => $this->payloads->make($call, $user, $balance, callOptions: $callOptions, blockedPeerIds: $blocked))->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    public function store(CreateCallRequest $request): JsonResponse
    {
        $user = $request->user();
        $result = $this->calls->create($user, $request->validated());

        return $this->json(['data' => [
            'call' => $this->payloads->make($result['call'], $user),
            'rtc' => $this->calls->rtcFor($user, $result['call']),
        ]], $result['created'] ? 201 : 200);
    }

    /** Find (or re-validate) a random-call host. Creates no call and charges nothing for the match; like POST /calls it may settle the caller's own stale calls first. */
    public function randomMatch(RandomMatchRequest $request): JsonResponse
    {
        $data = $request->validated();

        return $this->json(['data' => $this->calls->matchRandom(
            $request->user(),
            (string) $data['type'],
            array_values($data['exclude'] ?? []),
            $data['match_token'] ?? null,
        )]);
    }

    public function incoming(Request $request): JsonResponse
    {
        $user = $request->user();
        $call = $this->calls->incoming($user);

        return $this->json(['data' => $call ? $this->payloads->make($call, $user) : null]);
    }

    public function show(Request $request, CallSession $call): JsonResponse
    {
        $user = $request->user();

        return $this->json(['data' => ['call' => $this->payloads->make($this->calls->show($user, $call), $user)]]);
    }

    /** Remove a finished call from the viewer's own history. The row is kept for the other participant, billing and admin. */
    public function hide(Request $request, CallSession $call): JsonResponse
    {
        $hidden = $this->calls->hide($request->user(), $call);

        return $this->json(['data' => ['id' => $hidden->getKey(), 'hidden' => true]]);
    }

    /** Hide every finished call up to the client's newest loaded id from this member's own history (a watermark; no call row changes). */
    public function clearHistory(ClearCallHistoryRequest $request): JsonResponse
    {
        $through = $this->calls->clearHistory($request->user(), (int) $request->validated('up_to_id'));

        return $this->json(['data' => ['cleared_through_id' => $through, 'cleared' => true]]);
    }

    public function accept(Request $request, CallSession $call): JsonResponse
    {
        $user = $request->user();
        $accepted = $this->calls->accept($user, $call);

        // The accept is already committed (and billed): a problem in the gift data must not turn it into a 500 the app would
        // treat as a failed accept. Fall back to the payload without gift data.
        try {
            $payload = $this->payloads->make($accepted, $user);
        } catch (Throwable $exception) {
            report($exception);
            $payload = $this->payloads->make($accepted, $user, withGifts: false);
        }

        return $this->json(['data' => ['call' => $payload, 'rtc' => $this->calls->rtcFor($user, $accepted)]]);
    }

    public function reject(Request $request, CallSession $call): JsonResponse
    {
        $user = $request->user();

        return $this->json(['data' => ['call' => $this->payloads->make($this->calls->reject($user, $call), $user)]]);
    }

    public function cancel(Request $request, CallSession $call): JsonResponse
    {
        $user = $request->user();

        return $this->json(['data' => ['call' => $this->payloads->make($this->calls->cancel($user, $call), $user)]]);
    }

    public function heartbeat(Request $request, CallSession $call): JsonResponse
    {
        $user = $request->user();

        return $this->json(['data' => ['call' => $this->payloads->make($this->calls->heartbeat($user, $call), $user)]]);
    }

    public function end(EndCallRequest $request, CallSession $call): JsonResponse
    {
        $user = $request->user();
        $ended = $this->calls->end($user, $call, (string) ($request->validated('reason') ?? 'hangup'));

        return $this->json(['data' => ['call' => $this->payloads->make($ended, $user)]]);
    }

    public function token(Request $request, CallSession $call): JsonResponse
    {
        $result = $this->calls->renewToken($request->user(), $call);

        return $this->json(['data' => ['rtc' => $result['rtc']]]);
    }

    /** Call payloads can carry RTC tokens and billing state, so they are never cacheable. */
    private function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'private, no-store, max-age=0')->header('Pragma', 'no-cache');
    }
}
