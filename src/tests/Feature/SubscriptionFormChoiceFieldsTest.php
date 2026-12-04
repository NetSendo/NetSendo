<?php

namespace Tests\Feature;

use App\Models\ContactList;
use App\Models\CustomField;
use App\Models\Subscriber;
use App\Models\SubscriptionForm;
use App\Models\User;
use App\Services\Forms\FormBuilderService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * Select, radio and checkbox custom fields on subscription forms (#143):
 * the right control in the generated HTML, and on submit only the field's
 * own options, a required consent enforced and the answer stored.
 */
class SubscriptionFormChoiceFieldsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;
    private ContactList $list;
    private CustomField $consent;
    private CustomField $plan;
    private CustomField $source;
    private CustomField $topics;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();

        $this->user = User::factory()->create();
        $this->list = ContactList::factory()->create(['user_id' => $this->user->id]);

        $this->consent = CustomField::factory()->checkbox()->create([
            'user_id' => $this->user->id,
            'name' => 'marketing_consent',
        ]);
        $this->plan = CustomField::factory()->select(['Basic', 'Pro'])->create([
            'user_id' => $this->user->id,
            'name' => 'plan',
        ]);
        $this->source = CustomField::factory()->radio(['Google', 'Friend'])->create([
            'user_id' => $this->user->id,
            'name' => 'source',
        ]);
        $this->topics = CustomField::factory()->create([
            'user_id' => $this->user->id,
            'name' => 'topics',
            'type' => 'checkbox',
            'options' => ['News', 'Offers', 'Events'],
        ]);
    }

    private function makeForm(array $required = [], array $extraFields = []): SubscriptionForm
    {
        $custom = fn (CustomField $field, string $label) => [
            'id' => 'custom_' . $field->id,
            'type' => $field->type,
            'label' => $label,
            'placeholder' => $label,
            'required' => in_array($field->id, $required, true),
        ];

        return SubscriptionForm::create([
            'user_id' => $this->user->id,
            'contact_list_id' => $this->list->id,
            'name' => 'Signup',
            'slug' => Str::random(12),
            'status' => 'active',
            'double_optin' => false,
            'honeypot_enabled' => false,
            'label_position' => 'above',
            'show_placeholders' => true,
            'fields' => array_merge([
                ['id' => 'email', 'type' => 'email', 'label' => 'Email', 'placeholder' => '', 'required' => true],
                $custom($this->consent, 'I agree to receive marketing emails'),
                $custom($this->plan, 'Plan'),
                $custom($this->source, 'How did you find us?'),
                $custom($this->topics, 'Topics'),
            ], $extraFields),
        ]);
    }

    private function submit(SubscriptionForm $form, array $fields, string $email = 'jan@example.com')
    {
        return $this->postJson('/subscribe/' . $form->slug, [
            'email' => $email,
            'fields' => $fields,
        ]);
    }

    private function storedValue(string $email, CustomField $field): ?string
    {
        $subscriber = Subscriber::where('email', $email)->first();

        return $subscriber?->fieldValues()->where('custom_field_id', $field->id)->value('value');
    }

    public function test_each_choice_field_renders_its_own_control(): void
    {
        $form = $this->makeForm(required: [$this->consent->id, $this->source->id]);

        $html = $this->get('/subscribe/form/' . $form->slug)->assertOk()->getContent();

        $consent = "custom_{$this->consent->id}";
        $plan = "custom_{$this->plan->id}";
        $source = "custom_{$this->source->id}";
        $topics = "custom_{$this->topics->id}";

        // Consent: one unchecked, required checkbox, labelled with its text
        $this->assertMatchesRegularExpression(
            '/<input type="checkbox" id="field-' . $consent . '" name="fields\[' . $consent . '\]" value="1" required>/',
            $html
        );
        $this->assertStringNotContainsString('checked', $html);
        $this->assertStringContainsString('I agree to receive marketing emails', $html);

        // Select with an empty first choice and the field's options
        $this->assertMatchesRegularExpression('/<select id="field-' . $plan . '" name="fields\[' . $plan . '\]"[^>]*>/', $html);
        $this->assertStringContainsString('<option value="">Plan</option><option value="Basic">Basic</option><option value="Pro">Pro</option>', $html);

        // Radio group, required
        foreach (['Google', 'Friend'] as $index => $option) {
            $this->assertStringContainsString(
                "<input type=\"radio\" id=\"field-{$source}-{$index}\" name=\"fields[{$source}]\" value=\"{$option}\" required>",
                $html
            );
        }

        // Checkbox group posting a list
        foreach (['News', 'Offers', 'Events'] as $index => $option) {
            $this->assertStringContainsString(
                "<input type=\"checkbox\" id=\"field-{$topics}-{$index}\" name=\"fields[{$topics}][]\" value=\"{$option}\">",
                $html
            );
        }

        // None of them is a text box any more
        foreach ([$consent, $plan, $source, $topics] as $id) {
            $this->assertDoesNotMatchRegularExpression('/<input type="text"[^>]*name="fields\[' . $id . '\]/', $html);
        }
    }

    public function test_the_js_embed_puts_the_whole_form_in_one_valid_string(): void
    {
        $form = $this->makeForm();

        $js = $this->get('/subscribe/js/' . $form->slug)->assertOk()->getContent();

        // One line: a raw newline inside a JS string literal is a syntax
        // error, and the old '...' literal had one on every form
        $this->assertSame(1, preg_match('/^    container\.innerHTML = (".*");$/m', $js, $matches));
        $this->assertSame(
            app(FormBuilderService::class)->generateHtmlCode($form->fresh()),
            json_decode($matches[1])
        );
    }

    public function test_the_fields_current_type_wins_over_the_copy_saved_in_the_form(): void
    {
        $form = $this->makeForm();
        $fields = $form->fields;
        $fields[2]['type'] = 'text'; // the plan field, saved before it became a select
        $form->update(['fields' => $fields]);

        $html = app(FormBuilderService::class)->generateHtmlCode($form->fresh());

        $this->assertStringContainsString('<select id="field-custom_' . $this->plan->id . '"', $html);
    }

    public function test_option_text_is_escaped(): void
    {
        $this->plan->update(['options' => ['<b>Pro</b> "x"']]);
        $form = $this->makeForm();

        $html = app(FormBuilderService::class)->generateHtmlCode($form->fresh());

        $this->assertStringContainsString('<option value="&lt;b&gt;Pro&lt;/b&gt; &quot;x&quot;">', $html);
        $this->assertStringNotContainsString('<b>Pro</b>', $html);
    }

    public function test_another_accounts_field_is_not_rendered_with_its_options(): void
    {
        $foreign = CustomField::factory()->select(['Secret A', 'Secret B'])->create([
            'user_id' => User::factory()->create()->id,
        ]);
        $form = $this->makeForm(extraFields: [[
            'id' => 'custom_' . $foreign->id,
            'type' => 'select',
            'label' => 'Foreign',
            'placeholder' => '',
            'required' => false,
        ]]);

        $html = app(FormBuilderService::class)->generateHtmlCode($form->fresh());

        $this->assertStringNotContainsString('Secret A', $html);
    }

    public function test_the_answers_are_stored(): void
    {
        $form = $this->makeForm(required: [$this->consent->id]);

        $this->submit($form, [
            "custom_{$this->consent->id}" => '1',
            "custom_{$this->plan->id}" => 'Pro',
            "custom_{$this->source->id}" => 'Friend',
            "custom_{$this->topics->id}" => ['Events', 'News'],
        ])->assertOk()->assertJson(['success' => true]);

        $this->assertSame('1', $this->storedValue('jan@example.com', $this->consent));
        $this->assertSame('Pro', $this->storedValue('jan@example.com', $this->plan));
        $this->assertSame('Friend', $this->storedValue('jan@example.com', $this->source));
        // In the order the field lists its options
        $this->assertSame('News, Events', $this->storedValue('jan@example.com', $this->topics));
    }

    public function test_a_required_consent_must_be_ticked(): void
    {
        $form = $this->makeForm(required: [$this->consent->id]);

        $this->submit($form, [])
            ->assertStatus(422)
            ->assertJson(['success' => false])
            ->assertJsonPath('message', 'Pole "I agree to receive marketing emails" jest wymagane');

        // A hidden "0" from a hand-written embed is not a consent either
        $this->submit($form, ["custom_{$this->consent->id}" => '0'])->assertStatus(422);

        $this->assertNull(Subscriber::where('email', 'jan@example.com')->first());
    }

    public function test_an_optional_consent_left_unticked_stores_nothing(): void
    {
        $form = $this->makeForm();

        $this->submit($form, ["custom_{$this->plan->id}" => 'Basic'])->assertOk();

        $this->assertNull($this->storedValue('jan@example.com', $this->consent));
        $this->assertSame('Basic', $this->storedValue('jan@example.com', $this->plan));
    }

    public function test_a_required_checkbox_group_needs_one_answer(): void
    {
        $form = $this->makeForm(required: [$this->topics->id]);

        $this->submit($form, ["custom_{$this->topics->id}" => []])
            ->assertStatus(422)
            ->assertJsonPath('message', 'Pole "Topics" jest wymagane');
    }

    public function test_a_value_outside_the_options_is_rejected(): void
    {
        $form = $this->makeForm();

        $cases = [
            ["custom_{$this->plan->id}" => 'Enterprise'],
            ["custom_{$this->source->id}" => 'TV'],
            ["custom_{$this->topics->id}" => ['News', 'Spam']],
            // One answer only for select and radio
            ["custom_{$this->plan->id}" => ['Basic', 'Pro']],
        ];

        foreach ($cases as $fields) {
            $this->submit($form, $fields)
                ->assertStatus(422)
                ->assertJson(['success' => false]);
        }

        $this->assertNull(Subscriber::where('email', 'jan@example.com')->first());
    }

    public function test_another_accounts_field_is_never_written(): void
    {
        $foreign = CustomField::factory()->create([
            'user_id' => User::factory()->create()->id,
        ]);
        $form = $this->makeForm();

        $this->submit($form, [
            "custom_{$foreign->id}" => 'injected',
            "custom_{$this->plan->id}" => 'Pro',
        ])->assertOk();

        $this->assertNull($this->storedValue('jan@example.com', $foreign));
        $this->assertSame('Pro', $this->storedValue('jan@example.com', $this->plan));
    }

    public function test_the_builder_lists_only_this_accounts_fields_with_their_options(): void
    {
        $foreign = CustomField::factory()->create([
            'user_id' => User::factory()->create()->id,
        ]);

        $custom = collect(app(FormBuilderService::class)->getAvailableFields($this->user->id)['custom'])->keyBy('id');

        $this->assertFalse($custom->has('custom_' . $foreign->id));
        $this->assertSame(['Basic', 'Pro'], $custom['custom_' . $this->plan->id]['options']);
        $this->assertSame([], $custom['custom_' . $this->consent->id]['options']);
    }
}
