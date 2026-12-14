<?php

namespace Tests\Feature\Admin;

use App\Models\AdminAuditLog;
use App\Models\AdminRole;
use App\Models\AdminUser;
use App\Models\CoinPackage;
use App\Models\CoinPurchase;
use App\Models\User;
use App\Support\CoinPackageImage;
use App\Support\ImageNormalizer;
use Database\Seeders\AdminAccessSeeder;
use Illuminate\Database\Events\TransactionBeginning;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use Throwable;

class AdminCoinPackageImageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(AdminAccessSeeder::class);
        Storage::fake('public');
    }

    public function test_create_with_image_stores_a_normalized_file_and_members_get_a_versioned_absolute_url(): void
    {
        $this->loginAs('finance-manager');

        $this->post('/admin/coin-packages', $this->payload(['image' => UploadedFile::fake()->image('upload.png', 200, 200)]))->assertSessionHasNoErrors();

        $package = CoinPackage::query()->where('code', 'image-pack')->firstOrFail();
        $ext = ImageNormalizer::extension();
        $this->assertMatchesRegularExpression('#^coin-packages/'.$package->id.'/[0-9a-f-]{36}\.'.$ext.'$#', $package->image_path);
        Storage::disk('public')->assertExists($package->image_path);
        $bytes = Storage::disk('public')->get($package->image_path);
        $this->assertStringStartsWith($ext === 'webp' ? 'RIFF' : "\x89PNG", $bytes);
        $this->assertSame([640, 480], array_slice(getimagesizefromstring($bytes), 0, 2));
        $this->assertTrue(ImageNormalizer::isNormalized($bytes));

        $url = $this->memberPackages('/api/v1/wallet/packages')[0]['image_url'];
        $this->assertSame(url('/storage/'.$package->image_path), $url);
        $this->assertMatchesRegularExpression('#^https?://[^/]+/storage/coin-packages/'.$package->id.'/[0-9a-f-]{36}\.'.$ext.'$#', $url);
    }

    public function test_update_with_image_adds_and_replaces_it_and_replace_deletes_the_old_file_and_changes_the_url(): void
    {
        $this->loginAs('finance-manager');
        $package = $this->package();

        $this->update($package, ['image' => UploadedFile::fake()->image('a.jpg', 120, 120)])->assertSessionHasNoErrors();
        $first = $package->fresh()->image_path;
        $this->assertStringEndsWith('.'.ImageNormalizer::extension(), $first);
        Storage::disk('public')->assertExists($first);
        $firstUrl = $this->memberPackages('/api/mobile/v1/wallet/packages')[0]['image_url'];

        $this->update($package, ['image' => UploadedFile::fake()->image('b.webp', 90, 90)])->assertSessionHasNoErrors();
        $second = $package->fresh()->image_path;
        $this->assertNotSame($first, $second);
        $this->assertStringEndsWith('.'.ImageNormalizer::extension(), $second);
        Storage::disk('public')->assertMissing($first);
        Storage::disk('public')->assertExists($second);
        $secondUrl = $this->memberPackages('/api/mobile/v1/wallet/packages')[0]['image_url'];
        $this->assertNotSame($firstUrl, $secondUrl);
    }

    public function test_update_without_a_file_keeps_the_image(): void
    {
        $this->loginAs('finance-manager');
        $package = $this->package();
        $this->update($package, ['image' => UploadedFile::fake()->image('a.png', 100, 100)]);
        $path = $package->fresh()->image_path;

        $this->update($package, ['name' => 'Renamed'])->assertSessionHasNoErrors();

        $this->assertSame($path, $package->fresh()->image_path);
        Storage::disk('public')->assertExists($path);
    }

    public function test_remove_image_deletes_the_file_and_nulls_the_field(): void
    {
        $this->loginAs('finance-manager');
        $package = $this->package();
        $this->update($package, ['image' => UploadedFile::fake()->image('a.png', 100, 100)]);
        $path = $package->fresh()->image_path;

        $this->update($package, ['remove_image' => '1'])->assertSessionHasNoErrors();

        $this->assertNull($package->fresh()->image_path);
        Storage::disk('public')->assertMissing($path);
        $this->assertNull($this->memberPackages('/api/v1/wallet/packages')[0]['image_url']);
    }

    public function test_listing_has_null_image_url_for_both_surfaces_without_an_image(): void
    {
        $this->package();

        foreach (['/api/v1/wallet/packages', '/api/mobile/v1/wallet/packages'] as $url) {
            $row = $this->memberPackages($url)[0];
            $this->assertArrayHasKey('image_url', $row);
            $this->assertNull($row['image_url']);
        }
    }

    public function test_image_url_is_the_same_on_website_and_mobile(): void
    {
        $package = $this->package(['image_path' => 'coin-packages/1/abc.png']);

        $this->assertSame(url('/storage/'.$package->image_path), $this->memberPackages('/api/v1/wallet/packages')[0]['image_url']);
        $this->assertSame(url('/storage/'.$package->image_path), $this->memberPackages('/api/mobile/v1/wallet/packages')[0]['image_url']);
    }

    /** @return array<string, array{0: callable(): UploadedFile}> */
    public static function rejectedImages(): array
    {
        return [
            'svg' => [fn () => UploadedFile::fake()->createWithContent('x.svg', '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100"><rect width="100" height="100"/></svg>')],
            'svg disguised as png' => [fn () => UploadedFile::fake()->createWithContent('x.png', '<svg xmlns="http://www.w3.org/2000/svg" width="100" height="100"><script>alert(1)</script></svg>')],
            'gif' => [fn () => UploadedFile::fake()->image('x.gif', 100, 100)],
            'php disguised as png' => [fn () => UploadedFile::fake()->createWithContent('x.png', '<?php system($_GET["c"]); ?>')],
            'too large' => [fn () => UploadedFile::fake()->image('x.png', 100, 100)->size(5121)],
            'too small' => [fn () => UploadedFile::fake()->image('x.png', 63, 63)],
            'too wide' => [fn () => UploadedFile::fake()->image('x.png', 2049, 100)],
            'too tall' => [fn () => UploadedFile::fake()->image('x.png', 100, 2049)],
        ];
    }

    #[DataProvider('rejectedImages')]
    public function test_unsafe_or_out_of_range_images_are_rejected_on_create_and_update(callable $make): void
    {
        $this->loginAs('finance-manager');

        $this->post('/admin/coin-packages', $this->payload(['image' => $make()]))->assertSessionHasErrors('image');
        $this->assertDatabaseCount('coin_packages', 0);

        $package = $this->package();
        $this->update($package, ['image' => $make()])->assertSessionHasErrors('image');
        $this->assertNull($package->fresh()->image_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_a_failed_transaction_deletes_the_new_file_and_keeps_the_old_one(): void
    {
        $this->loginAs('finance-manager');
        $package = $this->package();
        $this->update($package, ['image' => UploadedFile::fake()->image('a.png', 100, 100)]);
        $old = $package->fresh()->image_path;

        // The audit insert fails after the new file is written, so the whole update rolls back.
        Schema::drop('admin_audit_logs');
        $this->withoutExceptionHandling();
        $failed = false;
        try {
            $this->update($package, ['image' => UploadedFile::fake()->image('b.png', 100, 100)]);
        } catch (Throwable) {
            $failed = true;
        }

        $this->assertTrue($failed, 'The update should have failed.');
        $this->assertSame([$old], Storage::disk('public')->allFiles());
        $this->assertSame($old, $package->fresh()->image_path);
    }

    public function test_non_admins_and_admins_without_the_permission_cannot_change_images(): void
    {
        $package = $this->package();
        $upload = fn () => ['image' => UploadedFile::fake()->image('a.png', 100, 100)];

        $this->update($package, $upload())->assertRedirect();
        $this->post('/admin/coin-packages', $this->payload($upload()))->assertRedirect();

        $this->loginAs('customer-support');
        $this->update($package, $upload())->assertForbidden();
        $this->post('/admin/coin-packages', $this->payload($upload()))->assertForbidden();

        $this->assertNull($package->fresh()->image_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(1, CoinPackage::query()->count());
    }

    public function test_the_audit_row_records_the_image_change(): void
    {
        $this->loginAs('finance-manager');
        $this->post('/admin/coin-packages', $this->payload(['image' => UploadedFile::fake()->image('a.png', 100, 100)]));
        $package = CoinPackage::query()->where('code', 'image-pack')->firstOrFail();
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'coin_packages.created', 'subject_id' => (string) $package->id, 'after_values->image_path' => $package->image_path]);

        $created = $package->image_path;
        $this->update($package, ['image' => UploadedFile::fake()->image('b.png', 100, 100)]);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'coin_packages.updated', 'before_values->image_path' => $created, 'after_values->image_path' => $package->fresh()->image_path]);

        $current = $package->fresh()->image_path;
        $this->update($package, ['remove_image' => '1']);
        $this->assertDatabaseHas('admin_audit_logs', ['action' => 'coin_packages.updated', 'before_values->image_path' => $current, 'after_values->image_path' => null]);
    }

    public function test_an_image_only_change_does_not_expire_open_orders(): void
    {
        $this->loginAs('finance-manager');
        $package = $this->package();
        $user = User::factory()->create();
        $order = CoinPurchase::query()->forceCreate([
            'user_id' => $user->id, 'coin_package_id' => $package->id, 'provider' => 'razorpay', 'package_name' => $package->name, 'package_code' => $package->code,
            'coin_amount' => 100, 'bonus_coins' => 0, 'total_coins' => 100, 'amount_minor' => 2000, 'currency' => 'INR',
            'idempotency_key' => 'image-only-order-0001', 'status' => CoinPurchase::CREATED,
        ]);

        $this->update($package, ['image' => UploadedFile::fake()->image('a.png', 100, 100)])->assertSessionHasNoErrors();

        $this->assertSame(CoinPurchase::CREATED, $order->fresh()->status);
        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'coin_packages.open_orders_expired']);
    }

    public function test_admin_pages_expose_the_image_url(): void
    {
        $this->loginAs('finance-manager');
        $package = $this->package(['image_path' => 'coin-packages/1/abc.png']);
        $url = url('/storage/coin-packages/1/abc.png');

        $this->get('/admin/coin-packages')->assertInertia(fn ($page) => $page->where('packages.data.0.imageUrl', $url));
        $this->get('/admin/coin-packages/'.$package->id)->assertInertia(fn ($page) => $page->where('package.imageUrl', $url));
    }

    public function test_a_polyglot_png_with_appended_payload_is_re_encoded_and_the_payload_is_gone(): void
    {
        $this->loginAs('finance-manager');
        $package = $this->package();
        ob_start();
        imagepng(imagecreatetruecolor(100, 100));
        $png = (string) ob_get_clean();
        $payload = '<?php system($_GET["c"]); ?><script>alert(1)</script>POLYGLOT_MARKER_9f3a';
        $polyglot = $png.$payload;

        $this->update($package, ['image' => UploadedFile::fake()->createWithContent('poly.png', $polyglot)])->assertSessionHasNoErrors();

        $path = $package->fresh()->image_path;
        $this->assertNotNull($path);
        $stored = Storage::disk('public')->get($path);
        $this->assertStringStartsWith(ImageNormalizer::extension() === 'webp' ? 'RIFF' : "\x89PNG", $stored);
        $this->assertStringNotContainsString('POLYGLOT_MARKER_9f3a', $stored);
        $this->assertStringNotContainsString('<?php', $stored);
        $this->assertStringNotContainsString('<script', $stored);
        $this->assertNotSame($polyglot, $stored);
    }

    public function test_a_png_with_a_payload_in_a_text_chunk_loses_the_payload(): void
    {
        $this->loginAs('finance-manager');
        $package = $this->package();
        ob_start();
        imagepng(imagecreatetruecolor(100, 100));
        $png = (string) ob_get_clean();
        $data = 'Comment'."\0".'<?php evil(); ?>CHUNK_MARKER_77';
        $chunk = pack('N', strlen($data)).'tEXt'.$data.pack('N', crc32('tEXt'.$data));
        $withChunk = substr($png, 0, 33).$chunk.substr($png, 33);
        $this->assertStringContainsString('CHUNK_MARKER_77', $withChunk);

        $this->update($package, ['image' => UploadedFile::fake()->createWithContent('t.png', $withChunk)])->assertSessionHasNoErrors();

        $this->assertStringNotContainsString('CHUNK_MARKER_77', Storage::disk('public')->get($package->fresh()->image_path));
    }

    public function test_a_huge_declared_dimension_png_is_rejected_without_decoding(): void
    {
        $this->loginAs('finance-manager');
        $package = $this->package();
        $chunk = static fn (string $type, string $data): string => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $bomb = "\x89PNG\r\n\x1a\n".$chunk('IHDR', pack('NNCCCCC', 20000, 20000, 8, 2, 0, 0, 0)).$chunk('IDAT', gzcompress(str_repeat("\0", 64))).$chunk('IEND', '');
        $this->assertLessThan(1024, strlen($bomb));
        $before = memory_get_peak_usage(true);

        $this->update($package, ['image' => UploadedFile::fake()->createWithContent('bomb.png', $bomb)])->assertSessionHasErrors('image');
        $this->post('/admin/coin-packages', $this->payload(['image' => UploadedFile::fake()->createWithContent('bomb.png', $bomb)]))->assertSessionHasErrors('image');

        // A 20000x20000 truecolor decode would need 1.6 GB; staying far below proves GD never allocated it.
        $this->assertLessThan(256 * 1024 * 1024, memory_get_peak_usage(true) - $before);
        $this->assertNull($package->fresh()->image_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    public function test_remove_image_together_with_a_new_image_keeps_the_new_image(): void
    {
        $this->loginAs('finance-manager');
        $package = $this->package();
        $this->update($package, ['image' => UploadedFile::fake()->image('a.png', 100, 100)]);
        $old = $package->fresh()->image_path;

        $this->update($package, ['remove_image' => '1', 'image' => UploadedFile::fake()->image('b.png', 100, 100)])->assertSessionHasNoErrors();

        $new = $package->fresh()->image_path;
        $this->assertNotNull($new);
        $this->assertNotSame($old, $new);
        Storage::disk('public')->assertExists($new);
        Storage::disk('public')->assertMissing($old);
        $this->assertSame([$new], Storage::disk('public')->allFiles());
    }

    public function test_remove_image_on_a_package_without_an_image_is_a_no_op(): void
    {
        $this->loginAs('finance-manager');
        $package = $this->package();

        $this->update($package, ['remove_image' => '1'])->assertSessionHasNoErrors();

        $this->assertNull($package->fresh()->image_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertNull($this->memberPackages('/api/v1/wallet/packages')[0]['image_url']);
    }

    public function test_image_path_cannot_be_set_from_request_input(): void
    {
        $this->loginAs('finance-manager');

        $this->post('/admin/coin-packages', $this->payload(['image_path' => 'coin-packages/1/evil.png']))->assertSessionHasNoErrors();
        $created = CoinPackage::query()->where('code', 'image-pack')->firstOrFail();
        $this->assertNull($created->image_path);

        $this->update($created, ['image_path' => 'coin-packages/1/evil.png'])->assertSessionHasNoErrors();
        $this->assertNull($created->fresh()->image_path);

        // An existing image is not repointed either, and the real file is untouched.
        $this->update($created, ['image' => UploadedFile::fake()->image('a.png', 100, 100)]);
        $real = $created->fresh()->image_path;
        $this->update($created, ['image_path' => '../../.env'])->assertSessionHasNoErrors();
        $this->assertSame($real, $created->fresh()->image_path);
        Storage::disk('public')->assertExists($real);
    }

    public function test_a_failed_create_transaction_leaves_no_file_and_no_row(): void
    {
        $this->loginAs('finance-manager');
        Schema::drop('admin_audit_logs');
        $this->withoutExceptionHandling();
        $failed = false;
        try {
            $this->post('/admin/coin-packages', $this->payload(['image' => UploadedFile::fake()->image('a.png', 100, 100)]));
        } catch (Throwable) {
            $failed = true;
        }

        $this->assertTrue($failed, 'The create should have failed.');
        $this->assertSame([], Storage::disk('public')->allFiles());
        $this->assertSame(0, CoinPackage::query()->count());
    }

    public function test_delete_refuses_paths_it_did_not_write(): void
    {
        Storage::disk('public')->put('other/keep.png', 'x');
        Storage::disk('public')->put('coin-packages/keep.png', 'x');

        CoinPackageImage::delete('other/keep.png');
        CoinPackageImage::delete('coin-packages/../other/keep.png');
        CoinPackageImage::delete('coin-packages/keep.png');

        Storage::disk('public')->assertExists('other/keep.png');
        Storage::disk('public')->assertExists('coin-packages/keep.png');
    }

    public function test_normalize_command_dry_run_changes_nothing(): void
    {
        $package = $this->packageWithStoredPhoto();
        $old = $package->image_path;

        $this->artisan('coin-packages:normalize-images', ['--dry-run' => true])->assertSuccessful();

        $this->assertSame($old, $package->fresh()->image_path);
        $this->assertSame([$old], Storage::disk('public')->allFiles());
        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'coin_packages.image_normalized']);
    }

    public function test_normalize_command_rewrites_paths_archives_originals_audits_and_is_idempotent(): void
    {
        $package = $this->packageWithStoredPhoto();
        $other = $this->package(['code' => 'plain', 'name' => 'Plain', 'display_order' => 2]);
        $old = $package->image_path;

        $this->artisan('coin-packages:normalize-images')->assertSuccessful();

        $new = $package->fresh()->image_path;
        $this->assertNotSame($old, $new);
        $this->assertMatchesRegularExpression(CoinPackageImage::PATTERN, $new);
        $this->assertStringEndsWith('.'.ImageNormalizer::extension(), $new);
        // The original is moved to an archive path, never deleted, and that path can not be matched by a delete().
        $archive = dirname($old).'/originals/'.basename($old);
        Storage::disk('public')->assertMissing($old);
        Storage::disk('public')->assertExists($archive);
        $this->assertSame(0, preg_match(CoinPackageImage::PATTERN, $archive));
        CoinPackageImage::delete($archive);
        Storage::disk('public')->assertExists($archive);
        $this->assertEqualsCanonicalizing([$new, $archive], Storage::disk('public')->allFiles());
        $this->assertTrue(ImageNormalizer::isNormalized(Storage::disk('public')->get($new)));
        $this->assertNull($other->fresh()->image_path);
        $this->assertDatabaseHas('admin_audit_logs', [
            'action' => 'coin_packages.image_normalized', 'admin_user_id' => null, 'subject_id' => (string) $package->id,
            'before_values->image_path' => $old, 'after_values->image_path' => $new,
        ]);

        // Second run: already normalized, so nothing is rewritten.
        $this->artisan('coin-packages:normalize-images')->assertSuccessful();

        $this->assertSame($new, $package->fresh()->image_path);
        $this->assertEqualsCanonicalizing([$new, $archive], Storage::disk('public')->allFiles());
        $this->assertSame(1, AdminAuditLog::query()->where('action', 'coin_packages.image_normalized')->count());
    }

    public function test_normalize_command_reports_a_missing_file_and_keeps_the_row(): void
    {
        $package = $this->package(['image_path' => 'coin-packages/1/missing.jpg']);

        $this->artisan('coin-packages:normalize-images')->assertFailed();

        $this->assertSame('coin-packages/1/missing.jpg', $package->fresh()->image_path);
    }

    public function test_normalize_command_drops_its_new_file_when_the_image_changed_meanwhile(): void
    {
        $package = $this->packageWithStoredPhoto();
        $old = $package->image_path;
        Storage::disk('public')->put('coin-packages/'.$package->id.'/other.png', 'x');
        $fired = false;
        // An admin replaces the image after the command read it, just before the row is locked.
        Event::listen(TransactionBeginning::class, function () use (&$fired, $package): void {
            if (! $fired) {
                $fired = true;
                DB::table('coin_packages')->where('id', $package->id)->update(['image_path' => 'coin-packages/'.$package->id.'/other.png']);
            }
        });

        $this->artisan('coin-packages:normalize-images')->assertSuccessful();

        $this->assertTrue($fired);
        $this->assertSame('coin-packages/'.$package->id.'/other.png', $package->fresh()->image_path);
        $this->assertEqualsCanonicalizing([$old, 'coin-packages/'.$package->id.'/other.png'], Storage::disk('public')->allFiles());
        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'coin_packages.image_normalized']);
    }

    public function test_normalize_command_keeps_the_original_and_removes_the_new_file_when_the_update_fails(): void
    {
        $package = $this->packageWithStoredPhoto();
        $old = $package->image_path;
        Schema::drop('admin_audit_logs');

        $this->artisan('coin-packages:normalize-images')->assertFailed();

        $this->assertSame($old, $package->fresh()->image_path);
        $this->assertSame([$old], Storage::disk('public')->allFiles());
    }

    public function test_normalize_command_counts_a_failed_store_and_leaves_the_row_and_original_alone(): void
    {
        $package = $this->packageWithStoredPhoto();
        $old = $package->image_path;
        $broken = \Mockery::mock(Storage::disk('public'))->makePartial();
        $broken->shouldReceive('put')->andReturn(false);
        Storage::set('public', $broken);

        $this->artisan('coin-packages:normalize-images')->assertFailed();

        $this->assertSame($old, $package->fresh()->image_path);
        Storage::disk('public')->assertExists($old);
        $this->assertDatabaseMissing('admin_audit_logs', ['action' => 'coin_packages.image_normalized']);
    }

    public function test_a_truncated_image_that_gd_cannot_decode_is_a_422_not_a_500(): void
    {
        $this->loginAs('finance-manager');
        $package = $this->package();
        ob_start();
        imagepng(imagecreatetruecolor(200, 200));
        $png = (string) ob_get_clean();
        // Valid header (so the size checks pass), cut off in the middle of the pixel data.
        $truncated = substr($png, 0, (int) (strlen($png) / 2));

        $this->update($package, ['image' => UploadedFile::fake()->createWithContent('cut.png', $truncated)])->assertSessionHasErrors('image');

        $this->assertNull($package->fresh()->image_path);
        $this->assertSame([], Storage::disk('public')->allFiles());
    }

    private function packageWithStoredPhoto(): CoinPackage
    {
        $package = $this->package();
        $img = imagecreatetruecolor(400, 300);
        imagefilledellipse($img, 200, 150, 200, 160, 0xD4A017);
        ob_start();
        imagejpeg($img, null, 90);
        $path = 'coin-packages/'.$package->id.'/11111111-2222-3333-4444-555555555555.jpg';
        Storage::disk('public')->put($path, (string) ob_get_clean());
        $package->forceFill(['image_path' => $path])->save();

        return $package;
    }

    /** @param array<string, mixed> $extra */
    private function payload(array $extra = []): array
    {
        return $extra + [
            'code' => 'image-pack', 'name' => 'Image pack', 'coin_amount' => 100, 'bonus_coins' => 0, 'price_minor' => 2000,
            'is_active' => '1', 'display_order' => 7, 'reason' => 'Add a pack image.',
        ];
    }

    /** Multipart update: a file cannot travel in a PATCH body, so the form posts with `_method` spoofing. */
    private function update(CoinPackage $package, array $changes)
    {
        $current = $package->fresh();

        return $this->post('/admin/coin-packages/'.$package->id, $changes + [
            '_method' => 'patch', 'code' => $current->code, 'name' => $current->name, 'coin_amount' => $current->coin_amount, 'bonus_coins' => $current->bonus_coins,
            'price_minor' => $current->price_minor, 'is_active' => $current->is_active ? '1' : '0', 'display_order' => $current->display_order, 'reason' => 'Change the image.',
        ]);
    }

    private function package(array $attributes = []): CoinPackage
    {
        return CoinPackage::query()->create($attributes + [
            'code' => 'starter', 'name' => 'Starter', 'coin_amount' => 100, 'bonus_coins' => 0, 'price_minor' => 2000,
            'currency_code' => 'INR', 'is_active' => true, 'display_order' => 1,
        ]);
    }

    /** @return list<array<string, mixed>> */
    private function memberPackages(string $url): array
    {
        $user = User::factory()->create(['status' => 'active']);
        $user->profile()->create(['account_type' => 'boy', 'date_of_birth' => now()->subYears(25)->toDateString(), 'city' => 'Test City']);

        return $this->actingAs($user, 'web')->getJson($url)->assertOk()->json('data');
    }

    private function loginAs(string $roleSlug): AdminUser
    {
        $admin = AdminUser::query()->create([
            'name' => 'Finance Admin',
            'email' => $roleSlug.'@finance.example.test',
            'password' => Hash::make('correct-horse-battery-staple'),
        ]);
        $admin->roles()->attach(AdminRole::query()->where('slug', $roleSlug)->value('id'));
        $this->post('/admin/login', ['email' => $admin->email, 'password' => 'correct-horse-battery-staple']);

        return $admin;
    }
}
