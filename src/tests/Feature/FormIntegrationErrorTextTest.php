<?php

namespace Tests\Feature;

use App\Models\ContactList;
use App\Models\FormIntegration;
use App\Models\SubscriptionForm;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * A form's webhook keeps the endpoint's answer as its last error. The answer
 * was stored whole and unchecked, so MySQL refused one that was not UTF-8 or
 * was over 64 KB: the reason was lost and the failure was counted twice.
 */
class FormIntegrationErrorTextTest extends TestCase
{
    use RefreshDatabase;

    private function integration(): FormIntegration
    {
        $user = User::factory()->create();
        $form = SubscriptionForm::create([
            'user_id' => $user->id,
            'contact_list_id' => ContactList::factory()->create(['user_id' => $user->id])->id,
            'name' => 'Signup',
            'status' => 'active',
            'fields' => [],
        ]);

        return FormIntegration::create([
            'subscription_form_id' => $form->id,
            'type' => 'webhook',
            'name' => 'Hook',
            'status' => 'active',
            'webhook_url' => 'https://hooks.example.com/form',
            'webhook_method' => 'POST',
        ])->refresh();
    }

    public function test_an_error_answer_that_is_not_utf8_is_kept_readably_and_counted_once(): void
    {
        Http::fake(['*' => Http::response(mb_convert_encoding('Błąd serwera', 'ISO-8859-2', 'UTF-8'), 500)]);
        $integration = $this->integration();

        $this->assertFalse($integration->trigger(['id' => 7]));

        $integration->refresh();
        $this->assertSame('HTTP 500: B??d serwera', $integration->last_error);
        $this->assertSame(1, $integration->error_count);
    }

    public function test_only_the_start_of_a_long_error_answer_is_kept(): void
    {
        $answer = str_repeat('Zażółć gęślą jaźń. ', 5000);
        Http::fake(['*' => Http::response($answer, 500)]);
        $integration = $this->integration();

        $this->assertFalse($integration->trigger(['id' => 7]));

        $integration->refresh();
        $this->assertSame(mb_substr('HTTP 500: ' . $answer, 0, 1000), $integration->last_error);
        $this->assertSame(1, $integration->error_count);
    }

    public function test_the_panel_can_show_an_error_that_is_not_utf8(): void
    {
        Http::fake(['*' => Http::response("Odmowa \xB1", 403)]);

        $this->assertSame(
            ['success' => false, 'message' => 'HTTP 403: Odmowa ?'],
            $this->integration()->sendTest(),
        );
    }
}
