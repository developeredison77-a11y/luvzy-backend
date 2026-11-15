<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\CoinPackage;
use App\Models\NotificationTemplate;
use App\Models\Story;
use App\Models\StoryReport;
use App\Models\User;
use App\Models\UserProfile;
use App\Models\UserReport;
use App\Models\WalletAccount;
use App\Models\WalletLedgerEntry;
use App\Models\WithdrawalPayoutDetails;
use App\Models\WithdrawalRequest;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use RuntimeException;

final class AdminDemoDataSeeder extends Seeder
{
    private const RECORDS_PER_MODULE = 51;

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Admin demo data can only be seeded in local or testing environments.');
        }

        DB::transaction(function (): void {
            $users = $this->seedUsers();
            $stories = $this->seedStories($users);

            $this->seedUserReports($users);
            $this->seedStoryReports($users, $stories);
            $this->seedCoinPackages();
            $this->seedWallets($users);
            $this->seedWithdrawals($users);
            $this->seedNotificationTemplates();
            $this->seedAuditLogs();
        });

        $this->command?->info('Seeded up to 51 synthetic records in each supported admin module.');
    }

    /** @return list<User> */
    private function seedUsers(): array
    {
        $users = [];
        $types = ['girl', 'boy', 'non_binary'];

        for ($number = 1; $number <= self::RECORDS_PER_MODULE; $number++) {
            $createdAt = $this->createdAt($number);
            $user = User::query()->firstOrCreate(
                ['email' => sprintf('demo.user.%03d@example.test', $number)],
                [
                    'name' => sprintf('Demo User %03d', $number),
                    'password' => Hash::make(Str::random(64)),
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ],
            );

            UserProfile::query()->firstOrCreate(
                ['user_id' => $user->getKey()],
                [
                    'account_type' => $types[($number - 1) % count($types)],
                    'date_of_birth' => Carbon::create(1990 + ($number % 15), (($number - 1) % 12) + 1, 1)->toDateString(),
                    'city' => sprintf('Demo City %02d', (($number - 1) % 20) + 1),
                    'occupation' => sprintf('Demo Occupation %02d', (($number - 1) % 15) + 1),
                    'bio' => sprintf('Synthetic profile details for admin panel testing, record %03d.', $number),
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ],
            );

            $users[] = $user;
        }

        return $users;
    }

    /** @param list<User> $users
     * @return list<Story>
     */
    private function seedStories(array $users): array
    {
        $stories = [];

        foreach ($users as $offset => $user) {
            $number = $offset + 1;
            $createdAt = $this->createdAt($number);
            $stories[] = Story::query()->firstOrCreate(
                ['user_id' => $user->getKey()],
                [
                    'media_type' => $number % 2 === 0 ? 'video' : 'image',
                    'media_size_bytes' => 250_000 + ($number * 1_000),
                    'status' => 'active',
                    'expires_at' => now()->addDays(7),
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ],
            );
        }

        return $stories;
    }

    /** @param list<User> $users */
    private function seedUserReports(array $users): void
    {
        $categories = ['spam', 'harassment', 'impersonation', 'inappropriate_content'];

        foreach ($users as $offset => $reportedUser) {
            $number = $offset + 1;
            $createdAt = $this->createdAt($number);
            UserReport::query()->firstOrCreate(
                ['reported_user_id' => $reportedUser->getKey(), 'category' => $categories[$offset % count($categories)]],
                [
                    'reporter_user_id' => $users[($offset + 1) % count($users)]->getKey(),
                    'description' => sprintf('Synthetic user report details for admin panel testing, record %03d.', $number),
                    'status' => 'open',
                    'priority' => ['normal', 'high', 'urgent'][$offset % 3],
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ],
            );
        }
    }

    /** @param list<User> $users
     * @param  list<Story>  $stories
     */
    private function seedStoryReports(array $users, array $stories): void
    {
        $categories = ['spam', 'harassment', 'safety_concern', 'inappropriate_content'];

        foreach ($stories as $offset => $story) {
            $number = $offset + 1;
            $createdAt = $this->createdAt($number);
            StoryReport::query()->firstOrCreate(
                ['story_id' => $story->getKey()],
                [
                    'reporter_user_id' => $users[($offset + 2) % count($users)]->getKey(),
                    'category' => $categories[$offset % count($categories)],
                    'description' => sprintf('Synthetic story report details for admin panel testing, record %03d.', $number),
                    'status' => 'open',
                    'priority' => ['normal', 'high', 'urgent'][$offset % 3],
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ],
            );
        }
    }

    private function seedCoinPackages(): void
    {
        for ($number = 1; $number <= self::RECORDS_PER_MODULE; $number++) {
            $createdAt = $this->createdAt($number);
            CoinPackage::query()->firstOrCreate(
                ['code' => sprintf('demo-package-%03d', $number)],
                [
                    'name' => sprintf('Demo Coin Package %03d', $number),
                    'coin_amount' => 100 * $number,
                    'bonus_coins' => 10 * ($number % 5),
                    'price_minor' => 9900 * $number,
                    'currency_code' => 'INR',
                    'is_active' => true,
                    'display_order' => $number,
                    'promotional_label' => $number % 3 === 0 ? 'Demo promotion' : null,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ],
            );
        }
    }

    /** @param list<User> $users */
    private function seedWallets(array $users): void
    {
        foreach ($users as $offset => $user) {
            $number = $offset + 1;
            $balance = 1_000 + ($number * 100);
            $createdAt = $this->createdAt($number);

            $wallet = WalletAccount::query()->firstOrCreate(
                ['user_id' => $user->getKey(), 'asset_type' => 'coins'],
                ['unit_code' => 'COIN', 'is_active' => true],
            );

            if (! WalletLedgerEntry::query()->where('wallet_account_id', $wallet->getKey())->exists()) {
                DB::table('wallet_accounts')->where('id', $wallet->getKey())->update(['balance_units' => $balance]);
                WalletLedgerEntry::query()->firstOrCreate(
                    ['idempotency_key' => sprintf('demo-wallet-credit-%03d', $number)],
                    [
                        'wallet_account_id' => $wallet->getKey(),
                        'direction' => 'credit',
                        'units' => $balance,
                        'balance_after' => $balance,
                        'reference_type' => 'demo_seed',
                        'reference_id' => sprintf('demo-user-%03d', $number),
                        'reason' => 'Synthetic opening balance for admin panel testing.',
                        'created_at' => $createdAt,
                    ],
                );
            }
        }
    }

    /** @param list<User> $users */
    private function seedWithdrawals(array $users): void
    {
        foreach ($users as $offset => $user) {
            $number = $offset + 1;
            $createdAt = $this->createdAt($number);
            $reference = $this->uuidFor('demo-withdrawal-'.$number);
            if (! DB::table('withdrawal_requests')->where('request_reference', $reference)->exists()) {
                DB::table('withdrawal_requests')->insert([
                    'request_reference' => $reference,
                    'user_id' => $user->getKey(),
                    'amount_minor' => 50_000 + ($number * 1_000),
                    'currency' => 'INR',
                    'status' => 'pending',
                    'requested_at' => $createdAt,
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ]);
            }

            $withdrawal = WithdrawalRequest::query()->where('request_reference', $reference)->firstOrFail();
            WithdrawalPayoutDetails::query()->firstOrCreate(
                ['withdrawal_request_id' => $withdrawal->getKey()],
                [
                    'account_holder_name' => $user->name,
                    'bank_name' => sprintf('Demo Cooperative Bank %02d', (($number - 1) % 9) + 1),
                    'account_number' => sprintf('000000%06d', $number),
                    'ifsc_code' => sprintf('DEMO0%06d', $number),
                    'is_demo' => true,
                ],
            );
        }
    }

    private function seedNotificationTemplates(): void
    {
        for ($number = 1; $number <= self::RECORDS_PER_MODULE; $number++) {
            $createdAt = $this->createdAt($number);
            NotificationTemplate::query()->firstOrCreate(
                ['title' => sprintf('Demo notification %03d', $number)],
                [
                    'channel' => 'in_app',
                    'message' => sprintf('Synthetic notification draft details for admin panel testing, record %03d.', $number),
                    'created_at' => $createdAt,
                    'updated_at' => $createdAt,
                ],
            );
        }
    }

    private function seedAuditLogs(): void
    {
        for ($number = 1; $number <= self::RECORDS_PER_MODULE; $number++) {
            $createdAt = $this->createdAt($number);
            $subjectId = (string) $number;
            if (! DB::table('admin_audit_logs')
                ->where('action', 'demo.seeded')
                ->where('subject_type', 'demo_record')
                ->where('subject_id', $subjectId)
                ->exists()) {
                DB::table('admin_audit_logs')->insert([
                    'admin_user_id' => null,
                    'action' => 'demo.seeded',
                    'subject_type' => 'demo_record',
                    'subject_id' => $subjectId,
                    'result' => 'success',
                    'reason' => 'Synthetic audit row for admin panel testing.',
                    'before_values' => null,
                    'after_values' => json_encode(['demo_record' => $number], JSON_THROW_ON_ERROR),
                    'ip_address' => null,
                    'user_agent' => null,
                    'request_id' => sprintf('demo-seed-%03d', $number),
                    'created_at' => $createdAt,
                ]);
            }
        }
    }

    private function createdAt(int $number): Carbon
    {
        return now()->subDays(self::RECORDS_PER_MODULE - $number)->startOfHour();
    }

    private function uuidFor(string $value): string
    {
        $hash = md5($value);

        return sprintf('%s-%s-%s-%s-%s', substr($hash, 0, 8), substr($hash, 8, 4), substr($hash, 12, 4), substr($hash, 16, 4), substr($hash, 20, 12));
    }
}
