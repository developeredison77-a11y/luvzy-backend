<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * Photo and story-media routes are image loads (one per card), so they must not spend the general
 * 'api' budget; a home page full of photos would otherwise exhaust it during normal navigation.
 */
final class MemberMediaThrottleTest extends TestCase
{
    /** @return iterable<string, array{string}> */
    public static function mediaRoutes(): iterable
    {
        foreach ([
            'api.website.home.active-profiles.photo',
            'api.website.home.active-girls.photo',
            'api.website.home.random-call-profile-photo',
            'api.website.home.story-media',
            'api.website.home.profile-photo',
            'api.website.spotlight.photo',
        ] as $name) {
            yield $name => [$name];
        }
    }

    /** @dataProvider mediaRoutes */
    public function test_media_routes_use_the_member_media_limiter_instead_of_api(string $name): void
    {
        $route = Route::getRoutes()->getByName($name);
        $this->assertNotNull($route, "Route [{$name}] is missing.");

        $throttles = array_values(array_filter(
            app('router')->gatherRouteMiddleware($route),
            static fn (string $middleware): bool => str_contains($middleware, 'ThrottleRequests'),
        ));

        $this->assertSame(['Illuminate\Routing\Middleware\ThrottleRequests:member-media'], $throttles);
    }

    public function test_data_routes_keep_the_api_limiter(): void
    {
        $route = Route::getRoutes()->getByName('api.website.home.stories.index');
        $throttles = array_filter(app('router')->gatherRouteMiddleware($route), static fn (string $m): bool => str_contains($m, 'ThrottleRequests'));

        $this->assertContains('Illuminate\Routing\Middleware\ThrottleRequests:api', array_values($throttles));
    }

    /** @return iterable<string, array{string}> */
    public static function chatReadRoutes(): iterable
    {
        foreach ([
            'api.chat.unread-count',
            'api.chat.conversations.index',
            'api.chat.conversations.show',
            'api.chat.messages.index',
        ] as $name) {
            yield $name => [$name];
        }
    }

    /** @dataProvider chatReadRoutes */
    public function test_chat_read_routes_use_the_chat_read_limiter_instead_of_api(string $name): void
    {
        $route = Route::getRoutes()->getByName($name);
        $this->assertNotNull($route, "Route [{$name}] is missing.");

        $throttles = array_values(array_filter(
            app('router')->gatherRouteMiddleware($route),
            static fn (string $middleware): bool => str_contains($middleware, 'ThrottleRequests'),
        ));

        $this->assertSame(['Illuminate\Routing\Middleware\ThrottleRequests:chat-read'], $throttles);
    }

    public function test_chat_writes_keep_the_api_limiter(): void
    {
        $send = Route::getRoutes()->getByName('api.chat.messages.store');
        $this->assertNotNull($send);
        $sendThrottles = array_values(array_filter(
            app('router')->gatherRouteMiddleware($send),
            static fn (string $middleware): bool => str_contains($middleware, 'ThrottleRequests'),
        ));

        $this->assertContains('Illuminate\Routing\Middleware\ThrottleRequests:api', $sendThrottles);
        $this->assertContains('Illuminate\Routing\Middleware\ThrottleRequests:30,1,chat-send', $sendThrottles);

        $read = Route::getRoutes()->getByName('api.chat.conversations.read');
        $this->assertNotNull($read);
        $readThrottles = array_values(array_filter(
            app('router')->gatherRouteMiddleware($read),
            static fn (string $middleware): bool => str_contains($middleware, 'ThrottleRequests'),
        ));

        $this->assertContains('Illuminate\Routing\Middleware\ThrottleRequests:api', $readThrottles);
    }
}
