<?php

declare(strict_types=1);

namespace App\Services\Calls;

use App\Models\CallGift;
use App\Models\CallGiftRequest;
use App\Models\Gift;
use App\Support\GiftImage;

/** The JSON shapes of gifts: a catalog entry, and the frozen gift on a call gift or request. One place, so every surface agrees. */
final class GiftCatalogPresenter
{
    /** Active gifts in display order, as the apps list them. @return list<array{id:int,code:string,name:string,coin_price:int,image_url:?string}> */
    public function catalog(): array
    {
        return Gift::query()->active()->orderBy('display_order')->orderBy('id')->get()
            ->map(fn (Gift $gift): array => $this->item($gift))->values()->all();
    }

    /** @return array{id:int,code:string,name:string,coin_price:int,image_url:?string} */
    public function item(Gift $gift): array
    {
        return [
            'id' => (int) $gift->getKey(),
            'code' => $gift->code,
            'name' => $gift->name,
            'coin_price' => (int) $gift->coin_price,
            'image_url' => GiftImage::url($gift->image_path),
        ];
    }

    /** The current gift in a `gift_price_changed` body. @return array{id:int,name:string,image_url:?string,coin_price:int} */
    public function changed(Gift $gift): array
    {
        return [
            'id' => (int) $gift->getKey(),
            'name' => $gift->name,
            'image_url' => GiftImage::url($gift->image_path),
            'coin_price' => (int) $gift->coin_price,
        ];
    }

    /** What a call gift or request froze. Legacy rows (no gift) read "Coins gift" with no image. @return array{gift_id:?int,name:string,image_url:?string,coins:int} */
    public function snapshot(CallGift|CallGiftRequest $row): array
    {
        return [
            'gift_id' => $row->gift_id === null ? null : (int) $row->gift_id,
            'name' => $row->displayName(),
            'image_url' => $row->imageUrl(),
            'coins' => (int) $row->coins,
        ];
    }
}
