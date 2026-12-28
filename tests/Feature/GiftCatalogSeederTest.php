<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Gift;
use Database\Seeders\DatabaseSeeder;
use Database\Seeders\GiftCatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

final class GiftCatalogSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_seeds_the_sixteen_gifts_without_images_in_price_order(): void
    {
        $this->seed(GiftCatalogSeeder::class);

        $gifts = Gift::query()->orderBy('display_order')->get();
        $this->assertCount(16, $gifts);
        $this->assertSame(['rose', 'bouquet', 'heart', 'jewel-box', 'kiss', 'perfume', 'bag', 'glass-box', 'heels', 'chocolate-box', 'watch', 'cake', 'teddy-bear', 'ring', 'necklace', 'crown'], $gifts->pluck('code')->all());
        $this->assertSame([5, 10, 15, 20, 25, 30, 35, 40, 45, 50, 55, 60, 70, 100, 250, 500], $gifts->pluck('coin_price')->all());
        $this->assertSame(range(0, 15), $gifts->pluck('display_order')->all());
        $this->assertSame([], $gifts->filter(fn (Gift $gift): bool => $gift->image_path !== null || ! $gift->is_active)->all());
        $this->assertSame('Jewel box', $gifts[3]->name);
    }

    public function test_it_never_overwrites_edits_and_only_appends_missing_codes(): void
    {
        $this->seed(GiftCatalogSeeder::class);
        Gift::query()->where('code', 'rose')->update(['name' => 'Edited', 'coin_price' => 7, 'is_active' => false, 'image_path' => 'gifts/1/a.png']);
        Gift::query()->where('code', 'crown')->delete();

        $this->seed(GiftCatalogSeeder::class);

        $rose = Gift::query()->where('code', 'rose')->firstOrFail();
        $this->assertSame(['Edited', 7, false, 'gifts/1/a.png'], [$rose->name, $rose->coin_price, $rose->is_active, $rose->image_path]);
        $this->assertSame(16, Gift::query()->count());
        $this->assertSame(15, Gift::query()->where('code', 'crown')->value('display_order'));
    }

    public function test_old_launch_names_are_renamed_by_code_and_nothing_else_changes(): void
    {
        $this->seed(GiftCatalogSeeder::class);
        // An existing database seeded before the rename: same codes, old names, admin images and prices.
        foreach (GiftCatalogSeeder::RENAMED as $code => $old) {
            Gift::query()->where('code', $code)->update(['name' => $old, 'coin_price' => 999, 'image_path' => "gifts/{$code}.png", 'is_active' => false]);
        }
        Gift::query()->where('code', 'heels')->update(['name' => 'Admin choice']);
        $before = Gift::query()->orderBy('id')->get(['id', 'code', 'coin_price', 'image_path', 'is_active', 'display_order'])->toArray();

        $this->seed(GiftCatalogSeeder::class);

        $this->assertSame('High five', Gift::query()->where('code', 'kiss')->value('name'));
        $this->assertSame('Trophy', Gift::query()->where('code', 'ring')->value('name'));
        $this->assertSame('Admin choice', Gift::query()->where('code', 'heels')->value('name'));
        $this->assertSame($before, Gift::query()->orderBy('id')->get(['id', 'code', 'coin_price', 'image_path', 'is_active', 'display_order'])->toArray());
        $this->assertSame(16, Gift::query()->count());
    }

    public function test_the_database_seeder_includes_the_catalog(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertSame(16, Gift::query()->count());
    }
}
