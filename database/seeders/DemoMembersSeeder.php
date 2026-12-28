<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\HostCallPlan;
use App\Models\HostCallPlanSelection;
use App\Models\User;
use App\Models\UserAgreementAcceptance;
use App\Models\UserProfile;
use App\Services\Wallet\MemberWalletService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

/**
 * Demo members for local testing: 100 girls and 750 boys, set up the same way a real phone sign-up is (active,
 * profile row, empty coin wallet, the Friendly call plan for girls) plus a birth date, city, occupation, bio,
 * interests and a sample profile photo from public/images/users/{women|men}, so they show on Home and Explore.
 * Every demo girl has accepted the current Host Terms, so she is listed with her presence and can receive chats and calls.
 *
 * Every member has a reserved phone number (girls +917000000001…, boys +918000000001…) and signs in with the
 * normal OTP flow. Running the seeder again skips numbers that already exist, so it never duplicates or overwrites;
 * it only adds the current Host Terms acceptance to existing demo girls that do not have it yet.
 * Not part of DatabaseSeeder; run it with: php artisan db:seed --class=DemoMembersSeeder
 */
final class DemoMembersSeeder extends Seeder
{
    public const GIRLS = 100;

    public const BOYS = 750;

    private const GIRL_PHONE_PREFIX = '+917';

    private const BOY_PHONE_PREFIX = '+918';

    private const PHOTO_EXTENSIONS = ['webp', 'jpg', 'jpeg', 'png'];

    private const GIRL_NAMES = ['Aadhya', 'Ananya', 'Diya', 'Ishita', 'Kavya', 'Meera', 'Nila', 'Riya', 'Sanya', 'Tara', 'Aishwarya', 'Anjali', 'Bhavana', 'Deepika', 'Divya', 'Gayathri', 'Harini', 'Jyothi', 'Keerthi', 'Lakshmi', 'Malavika', 'Nandana', 'Neha', 'Pooja', 'Priya', 'Revathi', 'Sneha', 'Shruthi', 'Swathi', 'Vidya', 'Aparna', 'Athira', 'Fathima', 'Gopika', 'Hiba', 'Nikhila', 'Parvathy', 'Reshma', 'Sreya', 'Zara'];

    private const BOY_NAMES = ['Aarav', 'Abhinav', 'Adithya', 'Akhil', 'Amal', 'Anand', 'Arjun', 'Arun', 'Ashwin', 'Basil', 'Christo', 'Deepak', 'Dev', 'Dhruv', 'Febin', 'Gautham', 'Hari', 'Irfan', 'Jithin', 'Joel', 'Karthik', 'Kiran', 'Midhun', 'Mohit', 'Nakul', 'Naveen', 'Nikhil', 'Nithin', 'Pranav', 'Rahul', 'Rakesh', 'Rohan', 'Sachin', 'Sanjay', 'Sharath', 'Shyam', 'Siddharth', 'Sreejith', 'Sudheer', 'Tejas', 'Tony', 'Varun', 'Vignesh', 'Vineeth', 'Vishnu', 'Vivek', 'Yash', 'Zubin', 'Aditya', 'Akash', 'Alan', 'Ajay', 'Bharath', 'Danish', 'Eldho', 'Faizal', 'Jerin', 'Manu', 'Rithik', 'Sahil'];

    private const SURNAMES = ['Nair', 'Menon', 'Thomas', 'Rao', 'Iyer', 'Shah', 'Joseph', 'Das', 'Kapoor', 'Pillai', 'Kurian', 'Varghese', 'Reddy', 'Sharma', 'Verma', 'Patel', 'Gupta', 'Krishnan', 'Mathew', 'George', 'Shetty', 'Kumar', 'Singh', 'Mehta', 'Bose', 'Chopra', 'Desai', 'Fernandes', 'Hegde', 'Jain', 'Kamath', 'Mishra', 'Naidu', 'Panicker', 'Raju', 'Sebastian', 'Thampi', 'Unni', 'Warrier', 'Xavier'];

    private const CITIES = ['Kochi', 'Thiruvananthapuram', 'Kozhikode', 'Thrissur', 'Bengaluru', 'Chennai', 'Hyderabad', 'Mumbai', 'Pune', 'Delhi', 'Kolkata', 'Ahmedabad', 'Jaipur', 'Coimbatore', 'Mysuru', 'Mangaluru', 'Goa', 'Chandigarh', 'Lucknow', 'Indore'];

    private const OCCUPATIONS = ['Software Engineer', 'Designer', 'Teacher', 'Doctor', 'Nurse', 'Architect', 'Accountant', 'Marketing Executive', 'Entrepreneur', 'Photographer', 'Student', 'Data Analyst', 'Content Writer', 'Chef', 'Lawyer', 'Pharmacist', 'Banker', 'Civil Engineer', 'HR Manager', 'Fitness Trainer'];

    private const INTERESTS = ['Music', 'Travel', 'Movies', 'Cooking', 'Reading', 'Fitness', 'Photography', 'Dancing', 'Gaming', 'Art', 'Yoga', 'Football', 'Cricket', 'Hiking', 'Coffee', 'Fashion', 'Pets', 'Writing', 'Singing', 'Food'];

    private const BIOS = [
        'Love long drives, good food and honest conversations.',
        'Coffee first, then everything else. Always up for a weekend trip.',
        'Weekend traveller, weekday dreamer. Looking for real connections.',
        'Music on, worries off. Let\'s talk about your favourite song.',
        'Simple, friendly and curious about people and places.',
        'Foodie at heart. Tell me the best place you have eaten at.',
        'Books, sunsets and a little bit of adventure.',
        'Here to meet kind people and have good conversations.',
    ];

    public function __construct(private readonly MemberWalletService $wallets) {}

    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo members can only be seeded in local or testing environments.');
        }

        // One unusable password for every demo member: they sign in with OTP, and hashing 850 passwords is slow.
        $password = Hash::make(Str::random(64));
        $girlPlan = HostCallPlan::query()->where('is_active', true)->orderByDesc('is_default')->orderBy('sort_order')->orderBy('id')->first();
        $photos = ['girl' => $this->samplePhotos('women'), 'boy' => $this->samplePhotos('men')];

        $created = ['girl' => 0, 'boy' => 0];
        foreach (['girl' => self::GIRLS, 'boy' => self::BOYS] as $type => $count) {
            for ($index = 0; $index < $count; $index++) {
                if ($this->createMember($type, $index, $password, $girlPlan, $photos[$type])) {
                    $created[$type]++;
                }
            }
        }

        if ($girlPlan === null) {
            $this->command?->warn('The Friendly call plan was not found, so demo girls have no call plan. Run HostCallPlanSeeder first.');
        }
        $this->command?->info(sprintf(
            'Demo members: %d girls and %d boys created (%d girls and %d boys already existed).',
            $created['girl'], $created['boy'], self::GIRLS - $created['girl'], self::BOYS - $created['boy'],
        ));
    }

    public static function phoneFor(string $type, int $index): string
    {
        return ($type === 'girl' ? self::GIRL_PHONE_PREFIX : self::BOY_PHONE_PREFIX).str_pad((string) ($index + 1), 9, '0', STR_PAD_LEFT);
    }

    /** @param list<string> $photos */
    private function createMember(string $type, int $index, string $password, ?HostCallPlan $girlPlan, array $photos): bool
    {
        $phone = self::phoneFor($type, $index);
        $existing = User::query()->where('phone_number', $phone)->first();
        if ($existing !== null) {
            if ($type === 'girl') {
                $this->acceptHostTerms($existing, Carbon::now());
            }

            return false;
        }

        $isGirl = $type === 'girl';
        $firstNames = $isGirl ? self::GIRL_NAMES : self::BOY_NAMES;
        // Every first name meets every surname before any full name repeats.
        $name = $firstNames[$index % count($firstNames)].' '.self::SURNAMES[intdiv($index, count($firstNames)) % count(self::SURNAMES)];
        $joinedAt = Carbon::now()->subMinutes(random_int(10, 60 * 24 * 60));

        $user = DB::transaction(function () use ($isGirl, $type, $index, $phone, $name, $password, $girlPlan, $joinedAt): User {
            $user = User::query()->create(['name' => $name, 'email' => null, 'password' => $password]);
            $user->forceFill([
                // Set here too: DatabaseSeeder runs without model events, which normally fill order_number.
                'order_number' => $user->getKey(),
                'status' => 'active',
                // Seven in ten members are online; boys always count as available on the website anyway.
                'presence_status' => $index % 10 < 7 ? 'online' : 'offline',
                // Girls normally wait for an admin to verify them; demo girls start verified so they are listed.
                'is_verified' => true,
                'phone_number' => $phone,
                'phone_verified_at' => $joinedAt,
                'created_at' => $joinedAt,
                'updated_at' => $joinedAt,
            ])->save();

            $interests = self::INTERESTS;
            shuffle($interests);
            // Demo members state their birth date at sign-up, so it is confirmed like a real registration.
            $user->profile()->make([
                'account_type' => $type,
                'date_of_birth' => Carbon::today()->subYears(random_int(18, 34))->subDays(random_int(0, 364))->toDateString(),
                'city' => self::CITIES[random_int(0, count(self::CITIES) - 1)],
                'occupation' => self::OCCUPATIONS[random_int(0, count(self::OCCUPATIONS) - 1)],
                'bio' => self::BIOS[random_int(0, count(self::BIOS) - 1)],
                'interests' => array_slice($interests, 0, random_int(3, 6)),
                'notifications_enabled' => random_int(0, 1) === 1,
            ])->confirmBirthDate(UserProfile::DOB_SOURCE_REGISTRATION)->save();

            if ($isGirl && $girlPlan !== null) {
                // Like a real sign-up: every girl earns, on the default plan, which she has not chosen herself yet.
                $user->forceFill(['is_paid_host' => true, 'host_call_plan_id' => $girlPlan->getKey(), 'host_plan_selected_at' => null])->save();
                HostCallPlanSelection::query()->create([
                    'host_user_id' => $user->getKey(),
                    'host_call_plan_id' => $girlPlan->getKey(),
                    'plan_name' => $girlPlan->name,
                    'plan_slug' => $girlPlan->slug,
                    'chat_message_limit' => $girlPlan->chat_message_limit,
                    'chat_coins_per_package' => $girlPlan->chat_coins_per_package,
                    'audio_coins_per_minute' => $girlPlan->audio_coins_per_minute,
                    'video_coins_per_minute' => $girlPlan->video_coins_per_minute,
                    'commission_percentage' => $girlPlan->commission_percentage,
                    'selected_at' => $joinedAt,
                ]);
            }
            if ($isGirl) {
                $this->acceptHostTerms($user, $joinedAt);
            }
            $this->wallets->coinWallet($user);

            return $user;
        });

        // Photos are spread evenly over the sample set; the file copy is outside the database transaction.
        if ($photos !== []) {
            $this->assignPhoto($user, $photos[$index % count($photos)]);
        }

        return true;
    }

    /**
     * Records the current Host Terms acceptance (same agreement, version and document hash a real acceptance stores),
     * once per girl and version, so demo hosts are not locked out of chats and calls or always shown as offline.
     */
    private function acceptHostTerms(User $girl, Carbon $acceptedAt): void
    {
        UserAgreementAcceptance::query()->firstOrCreate(
            [
                'user_id' => $girl->getKey(),
                'agreement' => UserAgreementAcceptance::AGREEMENT_HOST_TERMS,
                'version' => (string) config('legal.host_terms.version'),
            ],
            [
                'document_sha256' => config('legal.host_terms.sha256'),
                'accepted_at' => $acceptedAt,
                'ip_address' => null,
                'user_agent' => 'DemoMembersSeeder',
                'channel' => 'website',
            ],
        );
    }

    /** @return list<string> absolute paths, sorted so every run spreads the same pictures the same way */
    private function samplePhotos(string $folder): array
    {
        $files = array_values(array_filter(
            glob(public_path("images/users/{$folder}/*")) ?: [],
            fn (string $file): bool => is_file($file) && in_array(strtolower(pathinfo($file, PATHINFO_EXTENSION)), self::PHOTO_EXTENSIONS, true),
        ));
        sort($files);

        return $files;
    }

    /**
     * Same storage layout as DefaultProfilePhotoService, so the photo is served, replaced and deleted normally.
     * The file is hard-linked when the disk allows it: 850 full copies of the sample pictures would take about 1 GB,
     * while links share the bytes and removing one member's photo never touches anyone else's.
     */
    private function assignPhoto(User $user, string $source): void
    {
        $extension = strtolower(pathinfo($source, PATHINFO_EXTENSION));
        $path = 'user-profile-images/'.$user->getKey().'/default/'.Str::random(40).'.'.$extension;
        $disk = Storage::disk('local');

        try {
            $stored = false;
            $target = $this->localPath($path);
            if ($target !== null) {
                $disk->makeDirectory(dirname($path));
                $stored = @link($source, $target);
            }
            if (! $stored) {
                $stream = fopen($source, 'rb');
                if ($stream === false) {
                    return;
                }
                try {
                    $stored = $disk->writeStream($path, $stream);
                } finally {
                    if (is_resource($stream)) {
                        fclose($stream);
                    }
                }
            }

            if ($stored) {
                $user->forceFill(['profile_image_path' => $path])->save();
            }
        } catch (Throwable $exception) {
            $this->command?->warn("Could not add a photo for member {$user->getKey()}: {$exception->getMessage()}");
        }
    }

    /** The absolute file path when the local disk is a real directory on this machine (not a fake or remote disk). */
    private function localPath(string $path): ?string
    {
        if (config('filesystems.disks.local.driver') !== 'local') {
            return null;
        }

        try {
            $absolute = Storage::disk('local')->path($path);
        } catch (Throwable) {
            return null;
        }

        return str_starts_with($absolute, storage_path()) ? $absolute : null;
    }
}
