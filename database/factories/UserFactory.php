<?php

namespace Database\Factories;

use App\Models\User;
use App\Models\UserAgreementAcceptance;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * @extends Factory<User>
 */
class UserFactory extends Factory
{
    /**
     * The current password being used by the factory.
     */
    protected static ?string $password;

    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'name' => fake()->name(),
            'email' => fake()->unique()->safeEmail(),
            'email_verified_at' => now(),
            'password' => static::$password ??= Hash::make('password'),
            'remember_token' => Str::random(10),
        ];
    }

    /**
     * Records the acceptance of the CURRENT Host Terms (config `legal.host_terms`), as a host who accepted them has.
     * Boys ignore it; tests give it to every verified girl who must reach the member APIs.
     */
    public function acceptedHostTerms(?string $version = null): static
    {
        return $this->afterCreating(fn (User $user) => self::recordHostTermsAcceptance($user, $version));
    }

    /** Writes the acceptance row of the CURRENT Host Terms (or `$version`) for an existing user; for tests. */
    public static function recordHostTermsAcceptance(User $user, ?string $version = null): UserAgreementAcceptance
    {
        return UserAgreementAcceptance::query()->create([
            'user_id' => $user->getKey(),
            'agreement' => UserAgreementAcceptance::AGREEMENT_HOST_TERMS,
            'version' => $version ?? (string) config('legal.host_terms.version'),
            'document_sha256' => config('legal.host_terms.sha256'),
            'accepted_at' => now(),
            'ip_address' => '203.0.113.10',
            'user_agent' => 'PHPUnit',
            'channel' => 'website',
        ]);
    }

    /** Gives the acceptance only when `$condition` holds, e.g. `acceptedHostTermsIf($type === 'girl')` in a test's member helper. */
    public function acceptedHostTermsIf(bool $condition): static
    {
        return $condition ? $this->acceptedHostTerms() : $this;
    }

    /**
     * Indicate that the model's email address should be unverified.
     */
    public function unverified(): static
    {
        return $this->state(fn (array $attributes) => [
            'email_verified_at' => null,
        ]);
    }
}
