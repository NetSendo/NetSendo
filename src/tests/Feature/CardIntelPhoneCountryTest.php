<?php

namespace Tests\Feature;

use App\Models\AiIntegration;
use App\Models\CardIntelScan;
use App\Models\User;
use App\Services\AI\AiService;
use App\Services\CardIntel\CardIntelOcrService;
use App\Services\Phone\PhoneCountry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The card scanner put +48 in front of every nine-digit number it read, and its
 * prompt showed the AI a +48 number as the pattern, so a card from any other
 * country came out with a Polish country code. The number is now read with the
 * country of the account the scan belongs to, and left as printed when that does
 * not settle it.
 */
class CardIntelPhoneCountryTest extends TestCase
{
    use RefreshDatabase;

    /** The scanner with the AI replaced by a fixed answer; it keeps the prompt it was given. */
    private CardIntelOcrService $scanner;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('public');
        Storage::disk('public')->put('cards/card.png', 'not really a picture');

        $this->scanner = new class(app(AiService::class)) extends CardIntelOcrService
        {
            public string $printed = '';

            public string $prompt = '';

            protected function getVisionIntegration(): ?AiIntegration
            {
                return new AiIntegration();
            }

            protected function callVisionApi(AiIntegration $integration, string $base64Image, string $mimeType, string $prompt): string
            {
                $this->prompt = $prompt;

                return json_encode(['raw_text' => $this->printed, 'fields' => ['phone' => $this->printed]]);
            }
        };
    }

    private function phoneReadFor(User $user, string $printed): ?string
    {
        $scan = CardIntelScan::create([
            'user_id' => $user->id,
            'file_path' => 'cards/card.png',
            'status' => 'pending',
            'mode' => 'manual',
        ]);
        $this->scanner->printed = $printed;

        return $this->scanner->extractFromScan($scan)['fields']['phone'];
    }

    private function account(?string $timezone = null, ?string $country = null): User
    {
        return User::factory()->create(array_filter([
            'timezone' => $timezone,
            'settings' => $country === null ? null : [PhoneCountry::SETTING => $country],
        ]));
    }

    public function test_a_polish_account_still_reads_nine_digits_as_a_polish_number(): void
    {
        $this->assertSame('+48600100200', $this->phoneReadFor($this->account('Europe/Warsaw'), '600 100 200'));
    }

    public static function nationalNumbers(): array
    {
        return [
            'Brazil' => ['BR', '(11) 91234-5678', '+5511912345678'],
            'Germany' => ['DE', '0151 12345678', '+4915112345678'],
            'Spain' => ['ES', '612 345 678', '+34612345678'],
        ];
    }

    #[DataProvider('nationalNumbers')]
    public function test_a_national_number_gets_the_country_code_of_the_account(string $country, string $printed, string $read): void
    {
        $this->assertSame($read, $this->phoneReadFor($this->account(country: $country), $printed));
    }

    public function test_a_number_printed_with_its_country_code_keeps_it(): void
    {
        $this->assertSame('+4915112345678', $this->phoneReadFor($this->account('Europe/Warsaw'), '+49 151 1234-5678'));
        $this->assertSame('+4915112345678', $this->phoneReadFor($this->account(), '0049 151 12345678'));
    }

    public function test_without_a_country_the_number_stays_as_printed(): void
    {
        $this->assertSame('600100200', $this->phoneReadFor($this->account(), '600 100 200'));
    }

    public function test_a_number_that_is_not_one_of_the_accounts_country_stays_as_printed(): void
    {
        $this->assertSame('912345678', $this->phoneReadFor($this->account(country: 'BR'), '912 345 678'));
    }

    public function test_a_team_members_scan_is_read_with_the_account_owners_country(): void
    {
        $owner = $this->account(country: 'BR');
        $member = User::factory()->create(['admin_user_id' => $owner->id, 'timezone' => 'Europe/Warsaw']);

        $this->assertSame('+5511912345678', $this->phoneReadFor($member, '11 91234 5678'));
    }

    public function test_the_prompt_does_not_show_the_ai_a_polish_number(): void
    {
        $this->phoneReadFor($this->account(), '600 100 200');

        $this->assertNotSame('', $this->scanner->prompt);
        $this->assertStringNotContainsString('+48', $this->scanner->prompt);
    }
}
