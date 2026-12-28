<?php

declare(strict_types=1);

namespace Tests\Feature\Safety;

use App\Models\Story;
use App\Models\StoryComment;
use App\Models\User;
use App\Support\UgcTextGuard;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\CallFixtures;
use Tests\TestCase;

final class UgcGuardTest extends TestCase
{
    use CallFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->bootCallFixtures();
        Storage::fake('local');
    }

    /** @return array<string, array{string}> */
    public static function refusedText(): array
    {
        return [
            'phone' => ['call me on 98765 43210'],
            'email' => ['write to someone@example.com'],
            'solicitation' => ['available for paid meet'],
            'emoji keycap digits' => ["9\u{FE0F}\u{20E3}8\u{FE0F}\u{20E3}7\u{FE0F}\u{20E3}6\u{FE0F}\u{20E3}5\u{FE0F}\u{20E3}4\u{FE0F}\u{20E3}3\u{FE0F}\u{20E3}2\u{FE0F}\u{20E3}1\u{FE0F}\u{20E3}0\u{FE0F}\u{20E3}"],
            'letter o and l inside digits' => ['ping 98o76 5432l0'],
            'hindi digit words' => ['nau aath saat chhe paanch char teen do ek shunya'],
        ];
    }

    /** @return array<string, array{string}> */
    public static function allowedText(): array
    {
        return [
            'age and year' => ['I am 25, moved here in 2019'],
            'words next to numbers' => ['10 lol 20 times'],
            'everyday hindi' => ['do you like chai? ek baar try karo'],
            'degree' => ['B.Tech 2018 batch'],
        ];
    }

    #[DataProvider('allowedText')]
    public function test_ordinary_text_with_numbers_is_not_mistaken_for_contact_details(string $text): void
    {
        $this->assertNull(UgcTextGuard::violation($text));
    }

    #[DataProvider('refusedText')]
    public function test_comments_replies_and_captions_are_refused(string $text): void
    {
        [$boy, $story, $comment] = $this->storyWithComment();
        $this->actingAs($boy);

        $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => $text])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->postJson("/api/v1/home/stories/{$story->id}/comments/{$comment->id}/replies", ['body' => $text])->assertUnprocessable()->assertJsonValidationErrors('body');
        $this->post('/api/v1/home/stories', ['media' => UploadedFile::fake()->image('a.png'), 'caption' => $text], ['Accept' => 'application/json'])
            ->assertUnprocessable()->assertJsonValidationErrors('caption');
    }

    public function test_tags_cannot_split_a_number_in_a_comment(): void
    {
        [$boy, $story] = $this->storyWithComment();

        $this->actingAs($boy)->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => '98765<b></b>43210'])
            ->assertUnprocessable()->assertJsonValidationErrors('body');
    }

    public function test_profile_text_is_checked_and_normal_text_passes(): void
    {
        [$boy, $story] = $this->storyWithComment();
        $this->actingAs($boy);
        $base = ['date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Mysuru'];

        foreach (['bio' => 'mail someone@example.com', 'occupation' => 'escort'] as $field => $value) {
            $this->patchJson('/api/v1/home/profile', $base + [$field => $value])->assertUnprocessable()->assertJsonValidationErrors($field);
        }
        $this->patchJson('/api/v1/home/profile', $base + ['interests' => ['Music', 'paid meet']])->assertUnprocessable()->assertJsonValidationErrors('interests.1');

        $this->patchJson('/api/v1/home/profile', $base + ['bio' => 'I sleep 8 hours per night.', 'occupation' => 'Designer', 'interests' => ['Travel']])->assertOk();
        $this->postJson("/api/v1/home/stories/{$story->id}/comments", ['body' => 'Lovely picture!'])->assertSuccessful();
    }

    /** @return array{0:User,1:Story,2:StoryComment} */
    private function storyWithComment(): array
    {
        [$boy, $girl] = [$this->boy(), $this->girl()];
        $story = Story::query()->create(['user_id' => $girl->id, 'media_type' => 'image', 'media_path' => 'x.png', 'status' => 'active', 'published_at' => now(), 'expires_at' => now()->addHour()]);
        $comment = StoryComment::query()->create(['story_id' => $story->id, 'user_id' => $girl->id, 'body' => 'Hi']);

        return [$boy, $story, $comment];
    }
}
