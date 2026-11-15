<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;

final class OnlineOfflineDemoUsersSeeder extends Seeder
{
    public function run(): void
    {
        if (! app()->environment(['local', 'testing'])) {
            throw new RuntimeException('Demo presence users can only be seeded in local or testing environments.');
        }

        $imageDirectory = public_path('images/users/women');
        $images = collect(File::files($imageDirectory))
            ->filter(static fn (\SplFileInfo $file): bool => in_array(strtolower($file->getExtension()), ['jpg', 'jpeg', 'png', 'webp'], true))
            ->sortBy(static fn (\SplFileInfo $file): string => $file->getFilename())
            ->values();

        if ($images->count() < 10) {
            throw new RuntimeException('At least 10 images are required in public/images/users/women.');
        }

        $names = ['Aadhya Nair', 'Ananya Menon', 'Diya Thomas', 'Ishita Rao', 'Kavya Iyer', 'Meera Shah', 'Nila Joseph', 'Riya Das', 'Sanya Kapoor', 'Tara Pillai'];

        foreach ($names as $offset => $name) {
            $number = $offset + 1;
            $email = sprintf('demo.presence.%02d@example.test', $number);
            $user = User::query()->firstOrCreate(
                ['email' => $email],
                [
                    'name' => $name,
                    'password' => Hash::make(Str::random(64)),
                ],
            );

            UserProfile::query()->firstOrCreate(
                ['user_id' => $user->getKey()],
                ['account_type' => 'girl'],
            );

            $imageName = $images[$offset]->getFilename();
            $imagePath = sprintf('user-profile-images/%d/demo-%s', $user->getKey(), $imageName);
            Storage::disk('local')->put($imagePath, File::get($images[$offset]->getPathname()));

            $user->forceFill([
                'presence_status' => $number <= 7 ? 'online' : 'offline',
                'profile_image_path' => $imagePath,
            ])->save();
        }

        $this->command?->info('Seeded 10 demo users: 7 online and 3 offline.');
    }
}
