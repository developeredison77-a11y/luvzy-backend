<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Payments\DisputeSettlementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Concerns\AdminFinanceFixtures;
use Tests\TestCase;

final class RazorpayDuplicatePaymentDisputeTest extends TestCase
{
    use AdminFinanceFixtures;
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.razorpay' => [
            'key_id' => 'rzp_test_publicid', 'key_secret' => 'synthetic-secret', 'webhook_secret' => 'synthetic-webhook-secret',
            'base_url' => 'https://api.razorpay.com/v1', 'enabled' => true, 'mode' => 'test', 'currency' => 'INR',
            'platforms' => ['website' => true, 'android' => false, 'ios' => false],
        ]]);
    }

    public static function disputeCases(): array
    {
        $cases = [];
        foreach (['open', 'lost'] as $canonical) {
            foreach (['open', 'under_review', 'action_required', 'won', 'lost', 'closed'] as $duplicate) {
                foreach ([false, true] as $sweep) {
                    $cases["{$canonical} / {$duplicate} / ".($sweep ? 'sweep' : 'webhook')] = [$canonical, $duplicate, $sweep];
                }
            }
        }

        return $cases;
    }

    #[DataProvider('disputeCases')]
    public function test_duplicate_payment_dispute_does_not_replace_canonical_chargeback(string $state, string $duplicateState, bool $sweep): void
    {
        $buyer = $this->member();
        $purchase = $this->purchase($buyer, ['mode' => 'test', 'duplicate_payment_ids' => ['pay_duplicate']]);
        $service = app(DisputeSettlementService::class);
        $this->assertSame('dispute_recorded', $service->apply('disp_canonical', $purchase->provider_payment_id, $state));
        $this->assertNotNull($buyer->fresh()->coin_spending_paused_at);

        $this->assertSame(DisputeSettlementService::OTHER_PAYMENT, $service->apply('disp_duplicate', 'pay_duplicate', $duplicateState, $sweep));

        $this->assertSame('disp_canonical', $purchase->fresh()->dispute_id);
        $this->assertSame($state, $purchase->fresh()->dispute_status);
        $this->assertNotNull($buyer->fresh()->coin_spending_paused_at);
    }
}
