<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Gift;
use Illuminate\Database\Seeder;

/**
 * The launch gift catalog: 16 gifts without images (the admin uploads them). Non-overwriting: a gift whose code already
 * exists is left exactly as an administrator configured it; new ones are appended after the current last position.
 */
final class GiftCatalogSeeder extends Seeder
{
    /** @var list<array{string,string,int}> code, name, coins */
    public const CATALOG = [
        ['rose', 'Rose', 5],
        ['bouquet', 'Bouquet', 10],
        ['heart', 'Heart', 15],
        ['jewel-box', 'Jewel box', 20],
        ['kiss', 'Kiss', 25],
        ['perfume', 'Perfume', 30],
        ['bag', 'Bag', 35],
        ['glass-box', 'Glass box', 40],
        ['heels', 'Heels', 45],
        ['chocolate-box', 'Chocolate box', 50],
        ['watch', 'Watch', 55],
        ['cake', 'Cake', 60],
        ['teddy-bear', 'Teddy bear', 70],
        ['ring', 'Ring', 100],
        ['necklace', 'Necklace', 250],
        ['crown', 'Crown', 500],
    ];

    public function run(): void
    {
        $order = Gift::query()->exists() ? ((int) Gift::query()->max('display_order')) + 1 : 0;
        foreach (self::CATALOG as [$code, $name, $coins]) {
            if (Gift::query()->where('code', $code)->exists()) {
                continue;
            }
            Gift::query()->create(['code' => $code, 'name' => $name, 'coin_price' => $coins, 'is_active' => true, 'display_order' => min($order, 65535)]);
            $order++;
        }
    }
}
