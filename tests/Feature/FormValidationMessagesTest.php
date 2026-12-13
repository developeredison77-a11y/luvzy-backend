<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Http\Requests\Api\App\Auth\RegisterCustomerRequest as AppRegisterRequest;
use App\Http\Requests\Api\Safety\StoreUserReportRequest;
use App\Http\Requests\Api\StoreHostPayoutAccountRequest;
use App\Http\Requests\Api\StoreHostWithdrawalRequest;
use App\Http\Requests\Api\Website\Auth\RegisterCustomerRequest as WebsiteRegisterRequest;
use App\Http\Requests\Api\Website\Home\UpdateProfileRequest;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

/**
 * The backend owns form validation: these rules and their readable, field-specific
 * messages are what the website and the app show under each field.
 */
final class FormValidationMessagesTest extends TestCase
{
    /** @param array<string, mixed> $data @return array<string, array<int, string>> */
    private function errors(string $requestClass, array $data): array
    {
        /** @var FormRequest $request */
        $request = $requestClass::create('/', 'POST', $data);

        return Validator::make($data, $request->rules(), $request->messages())->errors()->toArray();
    }

    public function test_registration_names_must_be_letters_on_the_website_and_in_the_app(): void
    {
        foreach ([AppRegisterRequest::class, WebsiteRegisterRequest::class] as $class) {
            $this->assertSame(
                ['Use letters and spaces only (hyphens and apostrophes are allowed).'],
                $this->errors($class, ['name' => 'Asha 123'])['name'] ?? null,
                $class,
            );
            $this->assertArrayNotHasKey('name', $this->errors($class, ['name' => "Anne-Marie D'Souza"]), $class);
            $this->assertArrayNotHasKey('name', $this->errors($class, ['name' => 'प्रिया']), $class);
            $this->assertSame(['Please enter your full name.'], $this->errors($class, [])['name'] ?? null, $class);
        }
    }

    public function test_registration_and_profile_cities_need_a_letter(): void
    {
        $this->assertSame(['Enter a valid city name.'], $this->errors(AppRegisterRequest::class, ['city' => '12345'])['city'] ?? null);
        $this->assertSame(['Enter a valid city name.'], $this->errors(WebsiteRegisterRequest::class, ['city' => '12345'])['city'] ?? null);
        $this->assertSame(['Enter a valid city name.'], $this->errors(UpdateProfileRequest::class, ['city' => '12345'])['city'] ?? null);
        $this->assertArrayNotHasKey('city', $this->errors(UpdateProfileRequest::class, ['city' => 'Sector 17 Chandigarh']));
    }

    public function test_profile_date_of_birth_is_between_18_and_110_years(): void
    {
        $this->assertSame(
            ['Please check the year in your date of birth.'],
            $this->errors(UpdateProfileRequest::class, ['date_of_birth' => now()->subYears(112)->toDateString()])['date_of_birth'] ?? null,
        );
        $this->assertSame(
            ['You must be at least 18 years old to join.'],
            $this->errors(UpdateProfileRequest::class, ['date_of_birth' => now()->subYears(17)->toDateString()])['date_of_birth'] ?? null,
        );
        $this->assertArrayNotHasKey('date_of_birth', $this->errors(UpdateProfileRequest::class, ['date_of_birth' => now()->subYears(110)->toDateString()]));
    }

    public function test_payout_account_and_withdrawal_messages_name_the_problem(): void
    {
        $errors = $this->errors(StoreHostPayoutAccountRequest::class, ['account_number' => '12ab', 'ifsc_code' => 'BAD']);
        $this->assertSame(['Enter the account holder name.'], $errors['account_holder_name']);
        $this->assertSame(['Enter the bank name.'], $errors['bank_name']);
        $this->assertSame(['Enter a valid account number (9 to 18 digits).'], $errors['account_number']);
        $this->assertSame(['Enter a valid 11-character IFSC code, like ABCD0123456.'], $errors['ifsc_code']);

        $this->assertSame(['Enter an amount.'], $this->errors(StoreHostWithdrawalRequest::class, [])['amount']);
        $this->assertSame(['Enter a valid amount in rupees, like 500 or 500.50.'], $this->errors(StoreHostWithdrawalRequest::class, ['amount' => '5.555'])['amount']);
    }

    public function test_a_report_needs_a_reason(): void
    {
        $this->assertSame(['Choose a reason for your report.'], $this->errors(StoreUserReportRequest::class, [])['category'] ?? null);
        $this->assertSame(['Choose a reason for your report.'], $this->errors(StoreUserReportRequest::class, ['category' => 'nope'])['category'] ?? null);
    }
}
