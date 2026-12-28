<?php

declare(strict_types=1);

namespace Tests\Feature\Legal;

use App\Models\CallSession;
use App\Models\ChatConversation;
use App\Models\Story;
use App\Models\StoryComment;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Tests\Feature\Concerns\CallFixtures;
use Tests\Feature\Concerns\MemberTermsFixtures;
use Tests\TestCase;

final class MemberTermsGateTest extends TestCase
{
    use CallFixtures;
    use MemberTermsFixtures;
    use RefreshDatabase;

    /** Canonical names of every route that carries the gate. */
    private const GATED = [
        'api.calls.accept',
        'api.calls.random-match',
        'api.calls.rating.store',
        'api.calls.store',
        'api.chat.conversations.open',
        'api.chat.messages.store',
        'api.website.home.profile.photo.store',
        'api.website.home.profile.update',
        'api.website.home.stories.comments.store',
        'api.website.home.stories.replies.store',
        'api.website.home.stories.store',
    ];

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        config(['legal.member_terms.enforce' => true]);
    }

    public function test_exactly_the_listed_routes_are_gated_on_both_surfaces(): void
    {
        $gated = [];
        foreach (Route::getRoutes() as $route) {
            if (in_array('member.terms', $route->gatherMiddleware(), true)) {
                $gated[] = (string) $route->getName();
            }
        }
        $expected = [...self::GATED, ...array_map(static fn (string $name): string => 'mobile.'.$name, self::GATED)];

        $this->assertEqualsCanonicalizing($expected, $gated);
    }

    public function test_every_gated_route_refuses_a_member_who_has_not_accepted(): void
    {
        $boy = $this->boy(200);
        $this->actingAs($boy);
        $story = Story::query()->create(['user_id' => $this->girl()->id, 'media_type' => 'image', 'media_path' => 'x.png', 'status' => 'active', 'expires_at' => now()->addHour()]);
        $comment = StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $boy->id, 'body' => 'Hi']);
        $conversation = ChatConversation::query()->create(['boy_user_id' => $boy->id, 'girl_user_id' => $story->user_id]);
        $call = CallSession::query()->create(['caller_id' => $this->girl()->id, 'callee_id' => $boy->id, 'type' => 'video', 'mode' => 'direct', 'status' => CallSession::STATUS_RINGING, 'channel_name' => 'lvz_test', 'idempotency_key' => 'k', 'ring_expires_at' => now()->addMinute()]);

        foreach (self::GATED as $name) {
            $route = Route::getRoutes()->getByName($name);
            $uri = '/'.strtr($route->uri(), ['{story}' => $story->id, '{comment}' => $comment->id, '{conversation}' => $conversation->id, '{call}' => $call->id]);

            $this->json($route->methods()[0], $uri, [])->assertForbidden()
                ->assertJsonPath('code', 'terms_acceptance_required')
                ->assertJsonPath('member_terms.status', 'required')
                ->assertJsonPath('member_terms.terms_of_service.current_version', config('legal.member_terms.terms_of_service'));
        }
    }

    public function test_accepted_members_pass_and_an_old_version_does_not_count(): void
    {
        [$boy, $girl] = [$this->boy(200), $this->girl()];
        $this->acceptMemberTerms($girl);
        $this->acceptMemberTerms($boy, '2000-01-01');
        $body = ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'];

        $this->actingAs($boy)->postJson('/api/v1/calls', $body)->assertForbidden();
        $this->acceptMemberTerms($boy);
        $this->actingAs($boy)->postJson('/api/v1/calls', $body)->assertCreated();
    }

    public function test_a_host_who_has_not_accepted_is_treated_as_offline(): void
    {
        [$boy, $girl] = [$this->boy(200), $this->girl()];
        $this->acceptMemberTerms($boy);

        $this->actingAs($boy)->postJson('/api/v1/calls', ['type' => 'video', 'callee_id' => $girl->id, 'idempotency_key' => 'call-key-000001'])
            ->assertStatus(409)->assertJsonPath('message', __('errors.calls.host_offline'));
        $this->postJson('/api/v1/calls/random-match', ['type' => 'video'])->assertStatus(409);

        $this->acceptMemberTerms($girl);
        $this->postJson('/api/v1/calls/random-match', ['type' => 'video'])->assertOk()->assertJsonPath('data.match.user_id', $girl->id);
    }

    public function test_exempt_routes_and_an_ongoing_call_are_not_affected(): void
    {
        [$boy, $girl] = [$this->boy(500), $this->girl()];
        config(['legal.member_terms.enforce' => false]);
        $call = $this->answeredCall($boy, $girl);
        config(['legal.member_terms.enforce' => true]);
        $this->actingAs($boy);

        foreach (['/api/v1/wallet', '/api/v1/wallet/packages', '/api/v1/auth/me', '/api/v1/home', '/api/v1/safety/blocked', '/api/v1/support/requests', '/api/v1/notifications', '/api/v1/documents/terms-of-service', '/api/v1/calls'] as $uri) {
            $this->getJson($uri)->assertOk();
        }
        foreach (['heartbeat', 'token', 'end'] as $action) {
            $this->postJson("/api/v1/calls/{$call->id}/{$action}")->assertOk();
        }
        $this->postJson('/api/v1/safety/blocked', ['user_id' => $girl->id, 'scope' => 'all'])->assertOk();
        foreach (['/api/v1/wallet/play/orders', '/api/v1/safety/reports', '/api/v1/account/deletion', '/api/v1/host-terms/acceptance', '/api/v1/auth/logout'] as $uri) {
            $this->assertNotSame('terms_acceptance_required', $this->postJson($uri, [])->json('code'), $uri);
        }
    }
}
