<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\Gift;
use App\Services\Admin\CoinRevenueSettingsService;
use App\Services\Calls\GiftDailyCapService;
use App\Support\GiftImage;
use App\Support\ImageNormalizer;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia as Assert;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;
use Throwable;

/** Admin "Gift management": permissions, MFA, image lifecycle, ordering and remove-vs-deactivate. */
final class AdminGiftCatalogTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        Storage::fake('public');
    }

    private function gift(string $code = 'rose', int $price = 5, array $extra = []): Gift
    {
        return Gift::query()->create($extra + ['code' => $code, 'name' => ucfirst($code), 'coin_price' => $price, 'is_active' => true, 'display_order' => Gift::query()->count()]);
    }

    /** @return array<string, mixed> */
    private function payload(array $extra = []): array
    {
        return $extra + ['code' => 'new-gift', 'name' => 'New gift', 'coin_price' => 25, 'is_active' => '1', 'reason' => 'Add a gift.'];
    }

    /** Multipart update: a file cannot travel in a PATCH body, so the form posts with `_method` spoofing. */
    private function update(Gift $gift, array $changes)
    {
        $current = $gift->fresh();

        return $this->post('/admin/gift-catalog/'.$gift->id, $changes + [
            '_method' => 'patch', 'name' => $current->name, 'coin_price' => $current->coin_price, 'is_active' => $current->is_active ? '1' : '0', 'reason' => 'Edit the gift.',
        ]);
    }

    /** A call gift row that points at the gift (what makes it "in call history"). */
    private function useGift(Gift $gift, ?string $imagePath = null): void
    {
        $boy = $this->member('History Boy', '+919000000001');
        $girl = $this->member('History Girl', '+919000000002');
        $call = $this->callSession($boy, $girl);
        CallGift::query()->create([
            'call_session_id' => $call->id, 'sender_user_id' => $boy->id, 'recipient_user_id' => $girl->id, 'coins' => $gift->coin_price, 'host_paise' => 0,
            'idempotency_key' => 'history-key-00000001', 'gift_id' => $gift->id, 'gift_name' => $gift->name, 'gift_image_path' => $imagePath,
        ]);
    }

    public function test_permissions_and_mfa_are_enforced(): void
    {
        $this->loginAs('customer-support');
        $this->get('/admin/gift-catalog')->assertForbidden();
        $this->post('/admin/gift-catalog', $this->payload())->assertForbidden();
        $this->assertSame(0, Gift::query()->count());

        foreach (['store', 'reorder', 'update', 'destroy'] as $action) {
            $middleware = Route::getRoutes()->getByName('admin.gift-catalog.'.$action)->gatherMiddleware();
            $this->assertContains('admin.mfa.recent', $middleware, $action);
            $this->assertContains('admin.permission:gifts.settings.manage', $middleware, $action);
            $this->assertContains('admin.permission:gifts.view', $middleware, $action);
        }
    }

    public function test_a_viewer_can_read_but_not_write(): void
    {
        $this->loginWithPermissions(['gifts.view']);
        $gift = $this->gift();

        $this->get('/admin/gift-catalog')->assertOk()->assertInertia(fn (Assert $page) => $page->where('can.manage', false)->has('gifts', 1));
        $this->post('/admin/gift-catalog', $this->payload())->assertForbidden();
        $this->update($gift, ['name' => 'Hacked'])->assertForbidden();
        $this->delete('/admin/gift-catalog/'.$gift->id, ['reason' => 'x'])->assertForbidden();
        $this->assertSame('Rose', $gift->fresh()->name);
    }

    public function test_the_permission_is_renamed_for_the_catalog(): void
    {
        $this->assertDatabaseHas('admin_permissions', ['slug' => 'gifts.settings.manage', 'name' => 'Manage gift catalog and daily caps']);
    }

    public function test_create_update_and_audit(): void
    {
        $this->loginAs('finance-manager');

        $this->post('/admin/gift-catalog', $this->payload())->assertSessionHasNoErrors();
        $gift = Gift::query()->where('code', 'new-gift')->firstOrFail();
        $this->assertSame(25, $gift->coin_price);
        $this->assertSame(0, $gift->display_order);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'gifts.catalog.created', 'subject_id' => (string) $gift->id, 'reason' => 'Add a gift.']);

        $this->update($gift, ['name' => 'Renamed', 'coin_price' => 30])->assertSessionHasNoErrors();
        $this->assertSame(['Renamed', 30], [$gift->fresh()->name, $gift->fresh()->coin_price]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'gifts.catalog.updated', 'before_values->coin_price' => 25, 'after_values->coin_price' => 30]);

        $second = $this->post('/admin/gift-catalog', $this->payload(['code' => 'second']));
        $second->assertSessionHasNoErrors();
        $this->assertSame(1, Gift::query()->where('code', 'second')->value('display_order'));
    }

    public function test_the_code_is_create_only_and_validated(): void
    {
        $this->loginAs('finance-manager');
        $gift = $this->gift('rose');

        $this->update($gift, ['code' => 'other'])->assertSessionHasErrors('code');
        $this->assertSame('rose', $gift->fresh()->code);
        $this->post('/admin/gift-catalog', $this->payload(['code' => 'rose']))->assertSessionHasErrors('code');
        $this->post('/admin/gift-catalog', $this->payload(['code' => 'Bad Code']))->assertSessionHasErrors('code');
        $this->post('/admin/gift-catalog', $this->payload(['code' => 'x']))->assertSessionHasErrors('code');
    }

    public function test_an_active_gift_cannot_cost_more_than_the_per_pair_daily_limit(): void
    {
        $this->loginAs('finance-manager');
        $caps = app(GiftDailyCapService::class)->caps();
        $over = $caps['pair'] + 1;

        // Create: refused with a clear message when active, allowed at the limit and when inactive.
        $this->post('/admin/gift-catalog', $this->payload(['code' => 'too-dear', 'coin_price' => $over]))
            ->assertSessionHasErrors(['coin_price' => 'This price ('.number_format($over).' coins) is higher than the daily limit per boy and host ('.number_format($caps['pair']).' coins), so the gift could never be sent. Lower the price or raise the limit on the Gifts page first.']);
        $this->assertDatabaseMissing('gifts', ['code' => 'too-dear']);
        $this->post('/admin/gift-catalog', $this->payload(['code' => 'at-limit', 'coin_price' => $caps['pair']]))->assertSessionHasNoErrors();
        $this->post('/admin/gift-catalog', $this->payload(['code' => 'parked', 'coin_price' => $over, 'is_active' => '0']))->assertSessionHasNoErrors();

        // Update: raising an active gift's price past the limit is refused; the stored price is untouched.
        $rose = $this->gift('rose', 5);
        $this->update($rose, ['coin_price' => $over])->assertSessionHasErrors('coin_price');
        $this->assertSame(5, $rose->fresh()->coin_price);
        $this->update($rose, ['coin_price' => $caps['pair']])->assertSessionHasNoErrors();

        // Activate: an inactive gift priced above the limit cannot be switched on.
        $parked = Gift::query()->where('code', 'parked')->firstOrFail();
        $this->update($parked, ['is_active' => '1'])->assertSessionHasErrors('coin_price');
        $this->assertFalse($parked->fresh()->is_active);
        $this->update($parked, ['is_active' => '1', 'coin_price' => $caps['pair']])->assertSessionHasNoErrors();
        $this->assertTrue($parked->fresh()->is_active);
    }

    public function test_the_price_limit_follows_a_raised_per_pair_cap(): void
    {
        $admin = $this->loginAs('finance-manager');
        app(CoinRevenueSettingsService::class)->record(GiftDailyCapService::KEY_SENDER, GiftDailyCapService::CATEGORY, 5000, 'integer', now(), true, $admin->id, 'Raise');
        app(CoinRevenueSettingsService::class)->record(GiftDailyCapService::KEY_PAIR, GiftDailyCapService::CATEGORY, 3000, 'integer', now(), true, $admin->id, 'Raise');

        $this->post('/admin/gift-catalog', $this->payload(['code' => 'big', 'coin_price' => 3000]))->assertSessionHasNoErrors();
        $this->post('/admin/gift-catalog', $this->payload(['code' => 'bigger', 'coin_price' => 3001]))->assertSessionHasErrors('coin_price');
    }

    public function test_price_and_reason_rules(): void
    {
        $this->loginAs('finance-manager');

        foreach ([0, -1, 100001, 'abc', 1.5] as $bad) {
            $this->post('/admin/gift-catalog', $this->payload(['coin_price' => $bad]))->assertSessionHasErrors('coin_price');
        }
        $this->post('/admin/gift-catalog', $this->payload(['coin_price' => 1]))->assertSessionHasNoErrors();
        // Above the daily limits an active gift could never be sent, so only an inactive one may be that dear.
        $this->post('/admin/gift-catalog', $this->payload(['code' => 'top', 'coin_price' => 100000, 'is_active' => '0']))->assertSessionHasNoErrors();
        $this->post('/admin/gift-catalog', $this->payload(['code' => 'no-reason', 'reason' => '']))->assertSessionHasErrors('reason');
        $this->post('/admin/gift-catalog', $this->payload(['code' => 'long-name', 'name' => str_repeat('a', 81)]))->assertSessionHasErrors('name');
    }

    public function test_image_upload_replace_and_remove_manage_the_file(): void
    {
        $this->loginAs('finance-manager');

        $this->post('/admin/gift-catalog', $this->payload(['image' => UploadedFile::fake()->image('a.png', 200, 200)]))->assertSessionHasNoErrors();
        $gift = Gift::query()->where('code', 'new-gift')->firstOrFail();
        $this->assertMatchesRegularExpression('#^gifts/'.$gift->id.'/[0-9a-f-]{36}\.'.ImageNormalizer::extension().'$#', $gift->image_path);
        Storage::disk('public')->assertExists($gift->image_path);
        $bytes = Storage::disk('public')->get($gift->image_path);
        $this->assertSame([640, 480], array_slice(getimagesizefromstring($bytes) ?: [], 0, 2), 'The stored file is a standard 640x480 image.');
        $first = $gift->image_path;

        $this->update($gift, ['image' => UploadedFile::fake()->image('b.jpg', 120, 120)])->assertSessionHasNoErrors();
        $second = $gift->fresh()->image_path;
        $this->assertNotSame($first, $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);

        $this->update($gift, ['name' => 'Only a rename'])->assertSessionHasNoErrors();
        $this->assertSame($second, $gift->fresh()->image_path);

        $this->update($gift, ['remove_image' => '1'])->assertSessionHasNoErrors();
        $this->assertNull($gift->fresh()->image_path);
        Storage::disk('public')->assertMissing($second);
    }

    public function test_a_replaced_image_still_shown_by_call_history_is_kept(): void
    {
        $this->loginAs('finance-manager');
        $gift = $this->gift();
        $this->update($gift, ['image' => UploadedFile::fake()->image('a.png', 100, 100)])->assertSessionHasNoErrors();
        $old = $gift->fresh()->image_path;
        $this->useGift($gift->fresh(), $old);

        $this->update($gift, ['image' => UploadedFile::fake()->image('b.png', 100, 100)])->assertSessionHasNoErrors();

        $this->assertNotSame($old, $gift->fresh()->image_path);
        Storage::disk('public')->assertExists($old);
        $this->update($gift, ['remove_image' => '1']);
        Storage::disk('public')->assertExists($old);
    }

    /** @return array<string, array{0: callable(): UploadedFile}> */
    public static function rejectedImages(): array
    {
        return [
            'svg' => [fn () => UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100"><rect width="100" height="100"/></svg>')],
            'php disguised as png' => [fn () => UploadedFile::fake()->createWithContent('x.png', '<?php system($_GET["c"]); ?>')],
            'gif' => [fn () => UploadedFile::fake()->image('x.gif', 100, 100)],
            'too large' => [fn () => UploadedFile::fake()->image('x.png', 100, 100)->size(1025)],
            'too small' => [fn () => UploadedFile::fake()->image('x.png', 63, 63)],
            'too wide' => [fn () => UploadedFile::fake()->image('x.png', 2049, 100)],
        ];
    }

    #[DataProvider('rejectedImages')]
    public function test_invalid_images_are_rejected_and_nothing_is_stored(callable $make): void
    {
        $this->loginAs('finance-manager');

        $this->post('/admin/gift-catalog', $this->payload(['image' => $make()]))->assertSessionHasErrors('image');
        $this->assertSame(0, Gift::query()->count());
        $gift = $this->gift();
        $this->update($gift, ['image' => $make()])->assertSessionHasErrors('image');
        $this->assertNull($gift->fresh()->image_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_a_failed_transaction_deletes_the_new_file_and_keeps_the_old_one(): void
    {
        $this->loginAs('finance-manager');
        $gift = $this->gift();
        $this->update($gift, ['image' => UploadedFile::fake()->image('a.png', 100, 100)]);
        $old = $gift->fresh()->image_path;

        Schema::drop('admin_audit_logs');
        $this->withoutExceptionHandling();
        $failed = false;
        try {
            $this->update($gift, ['image' => UploadedFile::fake()->image('b.png', 100, 100)]);
        } catch (Throwable) {
            $failed = true;
        }

        $this->assertTrue($failed);
        $this->assertSame([$old], Storage::disk('public')->allFiles());
        $this->assertSame($old, $gift->fresh()->image_path);
    }

    public function test_reorder_moves_a_gift_and_writes_an_audit_row(): void
    {
        $this->loginAs('finance-manager');
        $a = $this->gift('aaa', 1);
        $b = $this->gift('bbb', 2);
        $c = $this->gift('ccc', 3);

        $this->patch('/admin/gift-catalog/order', ['gift_id' => $c->id, 'target_id' => $a->id, 'placement' => 'before'])->assertSessionHasNoErrors();

        $this->assertSame(['ccc', 'aaa', 'bbb'], Gift::query()->orderBy('display_order')->pluck('code')->all());
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'gifts.catalog.reordered', 'subject_id' => (string) $c->id, 'before_values->display_order' => 2, 'after_values->display_order' => 0]);
        $this->patch('/admin/gift-catalog/order', ['gift_id' => $c->id, 'target_id' => $c->id, 'placement' => 'before'])->assertSessionHasErrors('gift_id');
        $this->patch('/admin/gift-catalog/order', ['gift_id' => $b->id, 'target_id' => 99999, 'placement' => 'after'])->assertSessionHasErrors('target_id');
    }

    public function test_an_unused_gift_is_deleted_with_its_image(): void
    {
        $this->loginAs('finance-manager');
        $gift = $this->gift();
        $this->update($gift, ['image' => UploadedFile::fake()->image('a.png', 100, 100)]);
        $path = $gift->fresh()->image_path;

        $this->delete('/admin/gift-catalog/'.$gift->id, ['reason' => 'Retired.'])->assertSessionHas('success', 'Gift removed.');

        $this->assertNull(Gift::query()->find($gift->id));
        Storage::disk('public')->assertMissing($path);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'gifts.catalog.deleted', 'subject_id' => (string) $gift->id]);
    }

    public function test_a_gift_in_call_history_is_deactivated_not_deleted(): void
    {
        $this->loginAs('finance-manager');
        $gift = $this->gift();
        $this->useGift($gift);

        $this->delete('/admin/gift-catalog/'.$gift->id, ['reason' => 'Retired.'])
            ->assertSessionHas('success', 'This gift is in call history, so it was deactivated and kept.');

        $this->assertFalse($gift->fresh()->is_active);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'gifts.catalog.deactivated', 'subject_id' => (string) $gift->id]);
        $this->assertSame(1, CallGift::query()->count());
        $this->delete('/admin/gift-catalog/'.$gift->id, [])->assertSessionHasErrors('reason');
    }

    public function test_a_gift_only_in_a_request_is_also_kept(): void
    {
        $this->loginAs('finance-manager');
        $gift = $this->gift();
        $girl = $this->member('Req Girl', '+919000000003');
        $call = $this->callSession($this->member('Req Boy', '+919000000004'), $girl);
        CallGiftRequest::query()->create(['call_session_id' => $call->id, 'requested_by_user_id' => $girl->id, 'status' => 'declined', 'expires_at' => now(), 'gift_id' => $gift->id, 'gift_name' => 'Rose', 'coins' => 5]);

        $this->delete('/admin/gift-catalog/'.$gift->id, ['reason' => 'Retired.'])->assertSessionHas('success');

        $this->assertFalse($gift->fresh()->is_active);
    }

    public function test_the_index_lists_gifts_in_order_with_usage(): void
    {
        $this->loginAs('finance-manager');
        $this->gift('later', 9, ['display_order' => 5]);
        $first = $this->gift('first', 3, ['display_order' => 1, 'is_active' => false]);
        $this->useGift($first);

        $this->get('/admin/gift-catalog')->assertOk()->assertInertia(fn (Assert $page) => $page
            ->where('can.manage', true)
            ->where('nextDisplayOrder', 6)
            ->where('gifts.0.code', 'first')->where('gifts.0.timesUsed', 1)->where('gifts.0.inHistory', true)->where('gifts.0.isActive', false)
            ->where('gifts.1.code', 'later')->where('gifts.1.timesUsed', 0)->where('gifts.1.imageUrl', null));
    }

    public function test_delete_if_unreferenced_keeps_a_file_a_request_snapshot_still_uses(): void
    {
        $boy = $this->member('Req Boy', '+919000000011');
        $girl = $this->member('Req Girl', '+919000000012');
        $call = $this->callSession($boy, $girl);
        $gift = $this->gift('snap', 5);
        $path = 'gifts/'.$gift->id.'/snap.png';
        Storage::disk('public')->put($path, 'x');
        CallGiftRequest::query()->create([
            'call_session_id' => $call->id, 'requested_by_user_id' => $girl->id, 'coins' => 5,
            'status' => 'pending', 'expires_at' => now()->addMinute(), 'gift_id' => $gift->id, 'gift_name' => 'Snap', 'gift_image_path' => $path,
        ]);

        GiftImage::deleteIfUnreferenced($path);
        Storage::disk('public')->assertExists($path);

        CallGiftRequest::query()->update(['gift_image_path' => null]);
        GiftImage::deleteIfUnreferenced($path);
        Storage::disk('public')->assertMissing($path);
    }

    public function test_the_gift_image_class_only_deletes_its_own_paths(): void
    {
        Storage::disk('public')->put('coin-packages/1/keep.png', 'x');
        GiftImage::delete('coin-packages/1/keep.png');
        GiftImage::delete('../gifts/1/x.png');
        Storage::disk('public')->assertExists('coin-packages/1/keep.png');
        $this->assertNull(GiftImage::url(null));
        $this->assertSame(url('storage/gifts/1/a.png'), GiftImage::url('gifts/1/a.png'));
    }
}
