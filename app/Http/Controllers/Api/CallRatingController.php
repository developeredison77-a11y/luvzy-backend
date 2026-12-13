<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Requests\Api\Calls\CallHistoryRequest;
use App\Http\Requests\Api\Calls\RateCallRequest;
use App\Models\CallRating;
use App\Models\CallSession;
use App\Models\User;
use App\Services\Calls\CallPayloadBuilder;
use App\Services\Calls\CallRatingService;
use App\Services\Stories\StoryAccessService;
use App\Support\MemberPhoto;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** The caller rates the host after a completed call; the host reads her ratings. */
final class CallRatingController extends Controller
{
    public function __construct(
        private readonly CallRatingService $ratings,
        private readonly CallPayloadBuilder $payloads,
    ) {}

    public function store(RateCallRequest $request, CallSession $call): JsonResponse
    {
        $user = $request->user();
        $this->ratings->rate($user, $call, (int) $request->validated('stars'), $request->validated('comment'));

        return $this->respond($user, $call, 201);
    }

    public function skip(Request $request, CallSession $call): JsonResponse
    {
        $user = $request->user();
        $this->ratings->skip($user, $call);

        return $this->respond($user, $call, 201);
    }

    /** Average, count and 1-5 distribution of her rated calls, plus the rated calls newest first. Skips are excluded. */
    public function hostIndex(CallHistoryRequest $request): JsonResponse
    {
        $host = $request->user();
        $host->loadMissing('profile');
        abort_unless($host->profile?->account_type === 'girl', 403);

        $base = function () use ($host) {
            $query = CallRating::query()->where('rated_user_id', $host->getKey())->where('skipped', false)->whereNotNull('stars');
            // Ratings from members she blocked, or who blocked her, are hidden (and left out of the numbers).
            app(StoryAccessService::class)->excludeBlocked($query, $host, 'call_ratings.rater_user_id');

            return $query;
        };
        $counts = $base()->selectRaw('stars, count(*) as total')->groupBy('stars')->pluck('total', 'stars');
        $distribution = [];
        $count = 0;
        $sum = 0;
        foreach (range(1, 5) as $stars) {
            $distribution[(string) $stars] = (int) ($counts[$stars] ?? 0);
            $count += $distribution[(string) $stars];
            $sum += $stars * $distribution[(string) $stars];
        }

        $page = $base()->with(['call', 'rater.profile'])->orderByDesc('id')->paginate((int) $request->validated('per_page', 20));
        $now = now();

        return $this->json([
            'summary' => [
                'average' => $count > 0 ? round($sum / $count, 2) : null,
                'total' => $count,
                'distribution' => $distribution,
            ],
            'data' => $page->getCollection()->map(fn (CallRating $rating): array => [
                'call_id' => (int) $rating->call_session_id,
                'stars' => (int) $rating->stars,
                'comment' => $rating->comment,
                'created_at' => $rating->created_at?->toIso8601String(),
                'call_type' => $rating->call?->type,
                'duration_seconds' => $rating->call !== null ? $this->payloads->durationSeconds($rating->call, $now) : 0,
                // Same level of detail as the peer in her call payloads, minus ids: name and photo (a boy's age is never shown).
                'rater' => $rating->rater === null ? null : [
                    'name' => $rating->rater->name,
                    'photo' => MemberPhoto::url($rating->rater),
                ],
            ])->all(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'last_page' => $page->lastPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
            ],
        ]);
    }

    private function respond(User $user, CallSession $call, int $status): JsonResponse
    {
        $call = CallSession::query()->findOrFail($call->getKey());
        $payload = $this->payloads->make($call, $user);

        return $this->json(['data' => ['call' => $payload, 'rating' => $payload['rating']]], $status);
    }

    private function json(array $body, int $status = 200): JsonResponse
    {
        return response()->json($body, $status)->header('Cache-Control', 'private, no-store, max-age=0')->header('Pragma', 'no-cache');
    }
}
