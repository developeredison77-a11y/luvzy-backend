<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** An entry of the shared in-call gift catalog, priced in coins. Edited only from the admin Gift management module. */
final class Gift extends Model
{
    protected $fillable = ['code', 'name', 'coin_price', 'image_path', 'is_active', 'display_order'];

    protected function casts(): array
    {
        return [
            'coin_price' => 'integer',
            'is_active' => 'boolean',
            'display_order' => 'integer',
        ];
    }

    /**
     * @param  Builder<Gift>  $query
     * @return Builder<Gift>
     */
    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    /** What a call gift or request freezes at write time, so later catalog edits never change history. @return array{gift_id:int,gift_name:string,gift_image_path:?string,coins:int} */
    public function snapshot(): array
    {
        return [
            'gift_id' => (int) $this->getKey(),
            'gift_name' => $this->name,
            'gift_image_path' => $this->image_path,
            'coins' => (int) $this->coin_price,
        ];
    }

    public function callGifts(): HasMany
    {
        return $this->hasMany(CallGift::class);
    }

    public function callGiftRequests(): HasMany
    {
        return $this->hasMany(CallGiftRequest::class);
    }
}
