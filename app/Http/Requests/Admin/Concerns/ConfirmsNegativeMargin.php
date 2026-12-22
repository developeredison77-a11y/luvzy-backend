<?php

declare(strict_types=1);

namespace App\Http\Requests\Admin\Concerns;

use App\Services\Fraud\CoinMarginGuard;
use Illuminate\Validation\Validator;

/**
 * Admin saves that push the coin economy to a new or worse zero/negative margin (coin value, host plan commission, pack price)
 * need an explicit `confirm_negative_margin=true`. The confirmation is audited by the controller.
 */
trait ConfirmsNegativeMargin
{
    /** @var array<string, mixed>|null the margin that was confirmed, when it was negative */
    private ?array $confirmedMargin = null;

    /** @return array<string, mixed> The proposed change for CoinMarginGuard::evaluate(). */
    abstract protected function marginProposal(): array;

    /** Call from after(): adds the error when the proposed state has no margin and the admin did not confirm. */
    protected function checkMargin(Validator $validator): void
    {
        if ($validator->errors()->isNotEmpty()) {
            return;
        }
        $margin = app(CoinMarginGuard::class)->assess($this->marginProposal());
        // Only a margin this save makes negative or worse needs the confirmation (see CoinMarginGuard::assess).
        if (! $margin['needs_confirmation']) {
            return;
        }
        unset($margin['needs_confirmation']);
        if ($this->boolean('confirm_negative_margin')) {
            $this->confirmedMargin = $margin;

            return;
        }
        $validator->errors()->add('confirm_negative_margin', sprintf(
            'This change leaves no margin: the host share is INR %s per coin (%s%% of the coin value) but the cheapest active pack sells a coin for INR %s. Tick "Confirm negative margin" to save it anyway.',
            number_format((float) $margin['host_share_per_coin_inr'], 4), rtrim(rtrim(number_format((float) $margin['max_host_share_percent'], 2), '0'), '.'), number_format((float) $margin['cheapest_pack_per_coin_inr'], 4),
        ));
    }

    /** The margin figures when the save went through only because the admin confirmed a negative margin; otherwise null. */
    public function confirmedNegativeMargin(): ?array
    {
        return $this->confirmedMargin;
    }
}
