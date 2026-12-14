<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Calls\AcceptCallGiftRequestRequest;
use App\Http\Requests\Api\Calls\CreateCallGiftRequestRequest;
use App\Http\Requests\Api\Calls\SendCallGiftRequest;
use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\CallSession;
use App\Models\User;
use App\Services\Calls\CallGiftService;
use App\Services\Calls\CallPayloadBuilder;
use App\Services\Calls\GiftCatalogPresenter;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** Gifts during a paid call. Every response is `{data:{call, gift?|gift_request?}}` for the authenticated viewer. */
final class CallGiftController extends Controller
{
    public function __construct(
        private readonly CallGiftService $gifts,
        private readonly CallPayloadBuilder $payloads,
        private readonly GiftCatalogPresenter $presenter,
    ) {}

    /** The shared gift catalog (active gifts, in display order). Not viewer-specific, so a short private cache is fine. */
    public function catalog(Request $request): JsonResponse
    {
        return response()->json(['data' => [
            'gifts' => $this->presenter->catalog(),
            'reserve_coins' => (int) config('call_gifts.reserve_coins'),
        ]])->header('Cache-Control', 'private, max-age=60');
    }

    public function store(SendCallGiftRequest $request, CallSession $call): JsonResponse
    {
        $user = $request->user();
        $expected = $request->validated('expected_coins');
        $gift = $this->gifts->send(
            $user,
            $call,
            (int) $request->validated('gift_id'),
            (string) $request->validated('idempotency_key'),
            $expected === null ? null : (int) $expected,
        );

        return $this->giftResponse($user, $call, $gift);
    }

    public function storeRequest(CreateCallGiftRequestRequest $request, CallSession $call): JsonResponse
    {
        $user = $request->user();
        $created = $this->gifts->request($user, $call, (int) $request->validated('gift_id'));

        return $this->requestResponse($user, $call, $created);
    }

    public function accept(AcceptCallGiftRequestRequest $request, CallSession $call, CallGiftRequest $giftRequest): JsonResponse
    {
        $user = $request->user();
        $gift = $this->gifts->accept($user, $call, $giftRequest, (string) $request->validated('idempotency_key'));

        return $this->giftResponse($user, $call, $gift);
    }

    public function decline(Request $request, CallSession $call, CallGiftRequest $giftRequest): JsonResponse
    {
        $user = $request->user();

        return $this->requestResponse($user, $call, $this->gifts->decline($user, $call, $giftRequest));
    }

    public function cancel(Request $request, CallSession $call, CallGiftRequest $giftRequest): JsonResponse
    {
        $user = $request->user();

        return $this->requestResponse($user, $call, $this->gifts->cancel($user, $call, $giftRequest));
    }

    private function giftResponse(User $user, CallSession $call, CallGift $gift): JsonResponse
    {
        $snapshot = $this->presenter->snapshot($gift);

        return $this->json(['data' => [
            'call' => $this->payloads->make($call, $user),
            'gift' => [
                'id' => $gift->getKey(),
                'gift_id' => $snapshot['gift_id'],
                'name' => $snapshot['name'],
                'image_url' => $snapshot['image_url'],
                'coins' => $snapshot['coins'],
                'created_at' => $gift->created_at?->toIso8601String(),
            ],
        ]]);
    }

    private function requestResponse(User $user, CallSession $call, CallGiftRequest $giftRequest): JsonResponse
    {
        $snapshot = $this->presenter->snapshot($giftRequest);

        return $this->json(['data' => [
            'call' => $this->payloads->make($call, $user),
            'gift_request' => [
                'id' => $giftRequest->getKey(),
                'gift_id' => $snapshot['gift_id'],
                'name' => $snapshot['name'],
                'image_url' => $snapshot['image_url'],
                'coins' => $snapshot['coins'],
                'status' => $giftRequest->status,
                'expires_at' => $giftRequest->expires_at?->format('Y-m-d\TH:i:s.uP'),
                'mine' => (int) $giftRequest->requested_by_user_id === (int) $user->getKey(),
            ],
        ]]);
    }

    /** Call payloads carry billing state, so they are never cacheable. */
    private function json(array $body): JsonResponse
    {
        return response()->json($body)->header('Cache-Control', 'private, no-store, max-age=0')->header('Pragma', 'no-cache');
    }
}
