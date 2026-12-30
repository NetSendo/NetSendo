<?php

namespace Tests\Feature\Brain\Attachments;

use App\Models\AiBrainSettings;
use App\Models\AiConversation;
use App\Models\AiConversationMessage;
use App\Models\AiExecutionLog;
use App\Models\AiIntegration;
use App\Models\ApiKey;
use App\Models\BrainAttachment;
use App\Models\User;
use App\Services\AI\AiProviderInterface;
use App\Services\AI\AiService;
use App\Services\AI\ChatGptPlan\PlanLimitReached;
use App\Services\AI\ProviderError;
use App\Services\AI\Providers\AnthropicProvider;
use App\Services\AI\Providers\OpenAiProvider;
use App\Services\Brain\AgentOrchestrator;
use App\Services\Brain\Attachments\AttachmentRejected;
use App\Services\Brain\Attachments\AttachmentStore;
use App\Services\Brain\Attachments\ConversationFiles;
use App\Services\Brain\Attachments\PictureRoute;
use Closure;
use Generator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Factory;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Ai\ChatGptPlan\Concerns\FakesChatGptPlan;
use Tests\TestCase;

/** Files go with a chat message to the model, on the plain path and on the stream. */
class ChatWithFilesTest extends TestCase
{
    use FakesChatGptPlan;
    use RefreshDatabase;

    private const SWITCHED = 'Model claude-sonnet-4-5 did not accept the pictures. Model gpt-4o (OpenAI) answered.';

    private const NO_PICTURES = 'None of the connected models accepted the pictures, so this answer comes from the text alone.';

    private const PLAIN = '{"requires_agent": false, "agent": null, "intent": "question", "task_type": "general"}';

    private User $user;

    private AiIntegration $anthropic;

    /** @var list<array{provider: string, text: string, images: list<string>, stream: bool}> what the models were asked to answer */
    private array $asked = [];

    /** @var list<string> prompts of the classification */
    private array $classified = [];

    /** @var list<string> prompts of the title */
    private array $titled = [];

    /** @var list<string> providers that answer 400 to pictures */
    private array $refusing = [];

    /** @var array<string, int> models that are broken, with the status they answer */
    private array $broken = [];

    private string $answer = 'It is a red car.';

    /** What a refusal of the pictures says */
    private string $refusal = 'This model does not support images';

    private ?int $refusalStatus = 400;

    /** @var ?Closure(): iterable<string> texts of a stream instead of the answer */
    private ?Closure $streamed = null;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        config(['netsendo.brain_attachments.enabled' => true]);
        $this->user = User::factory()->create(['locale' => 'en']);
        $this->anthropic = AiIntegration::create([
            'provider' => 'anthropic', 'name' => 'Anthropic', 'api_key' => 'a-test',
            'default_model' => 'claude-sonnet-4-5', 'is_active' => true,
        ]);
        AiBrainSettings::getForUser($this->user->id)->update([
            'preferred_integration_id' => $this->anthropic->id, 'work_mode' => 'manual',
        ]);
        $this->actingAs($this->user);

        Http::preventStrayRequests();
        Http::fake([
            'api.anthropic.com/*' => fn (Request $request) => $this->reply('anthropic', $request->data()),
            'api.openai.com/*' => fn (Request $request) => $this->reply('openai', $request->data()),
        ]);
        $this->app->instance(AiService::class, $this->streamingService());
    }

    public function test_a_message_with_a_photo_reaches_the_model_with_the_picture(): void
    {
        $photo = $this->attachment('photo.jpg');

        $response = $this->chat('What is this?', [$photo])->assertOk()
            ->assertJsonPath('message', 'It is a red car.')
            ->assertJsonPath('notices', []);

        $this->assertCount(1, $this->asked);
        $this->assertSame([$this->base64($photo)], $this->asked[0]['images']);
        $this->assertStringContainsString('image 1: photo.jpg', $this->asked[0]['text']);

        $question = $this->said('user')[0];
        $photo->refresh();
        $this->assertSame([$response->json('conversation_id'), $question->id], [$photo->ai_conversation_id, $photo->ai_conversation_message_id]);
        $this->assertSame('What is this?', $question->content);
        $this->assertArrayNotHasKey('file_notices', $this->said('assistant')[0]->metadata);
    }

    public function test_a_message_may_be_files_only(): void
    {
        $this->chat(null, [$this->attachment('photo.jpg')])->assertOk()->assertJsonPath('message', 'It is a red car.');

        $this->assertSame([''], array_column($this->said('user'), 'content'));
        $this->assertStringContainsString('[The user sent files without a message.', $this->asked[0]['text']);
        $this->assertSame([], $this->classified);
        $this->assertStringContainsString("User message: [Attached files: photo.jpg (image)]\n", $this->titled[0]);
    }

    public function test_files_only_are_streamed_without_a_classification(): void
    {
        $sent = $this->streamed('', [$this->attachment('photo.jpg')]);

        $this->assertSame('It is a red car.', $this->textOf($sent));
        $this->assertSame([], $this->classified);
        $this->assertTrue($this->said('assistant')[0]->metadata['streamed']);
        $this->assertStringContainsString("User message: [Attached files: photo.jpg (image)]\n", $this->titled[0]);
    }

    public function test_a_message_needs_text_or_files(): void
    {
        foreach (['brain.api.chat', 'brain.api.chat.stream'] as $route) {
            $this->postJson(route($route), [])->assertStatus(422)->assertJsonValidationErrors('message');
            $this->postJson(route($route), ['message' => '  ', 'attachments' => []])->assertStatus(422);
        }

        $this->assertSame(0, AiConversation::count());
    }

    public function test_the_stream_sends_pictures_too(): void
    {
        $photo = $this->attachment('photo.jpg');

        $sent = $this->streamed('What is this?', [$photo]);

        $this->assertSame('It is a red car.', $this->textOf($sent));
        $this->assertCount(1, $this->asked);
        $this->assertTrue($this->asked[0]['stream']);
        $this->assertSame([$this->base64($photo)], $this->asked[0]['images']);
        $this->assertSame([], end($sent)['notices']);
        $this->assertSame($this->said('user')[0]->id, $photo->fresh()->ai_conversation_message_id);
    }

    public function test_a_later_question_still_carries_the_photo(): void
    {
        $id = $this->chat('What is this?', [$this->attachment('photo.jpg')])->json('conversation_id');

        $this->chat('And which colour is it exactly, please?', [], $id)->assertOk();

        $this->assertCount(2, $this->asked);
        $this->assertCount(1, $this->asked[1]['images']);
        $this->assertStringContainsString('image 1: photo.jpg', $this->asked[1]['text']);
    }

    public function test_foreign_or_unknown_files_are_refused(): void
    {
        $foreign = app(AttachmentStore::class)->store(User::factory()->create(), $this->fixture('photo.jpg'), 'photo.jpg', 'web');
        $own = $this->attachment('photo.jpg');

        foreach (['brain.api.chat', 'brain.api.chat.stream'] as $route) {
            foreach ([[$foreign->id], [999999], [$own->id, $foreign->id]] as $ids) {
                $this->postJson(route($route), ['message' => 'Look', 'attachments' => $ids])
                    ->assertStatus(422)
                    ->assertExactJson(['message' => __('brain.attachments.rejected.not_found'), 'reason' => 'not_found']);
            }
        }

        $this->assertSame([0, 0], [AiConversation::count(), AiConversationMessage::count()]);
        $this->assertSame([], $this->asked);
        $this->assertNull($own->fresh()->ai_conversation_message_id);
    }

    public function test_a_file_cannot_go_with_two_messages(): void
    {
        $photo = $this->attachment('photo.jpg');
        $id = $this->chat('What is this?', [$photo])->json('conversation_id');

        $this->chat('Something else', [$photo], $id)->assertStatus(422)->assertJsonPath('reason', 'not_found');
        $this->chat('What is this?', [$photo, $this->attachment('photo.jpg')], $id)->assertStatus(422);

        // Nor again with the same text, once the conversation went on
        $this->chat('And which colour is it exactly, please?', [], $id)->assertOk();
        $this->chat('What is this?', [$photo], $id)->assertStatus(422);

        $this->assertCount(2, $this->said('user'));
    }

    public function test_a_resend_after_a_broken_stream_does_not_double_the_message(): void
    {
        $photo = $this->attachment('photo.jpg');
        $question = $this->sentBefore('What is this?', $photo);

        // The panel does not know the conversation yet when the stream of a first message breaks
        $this->postJson(route('brain.api.chat'), ['message' => 'What is this?', 'force_new' => true, 'attachments' => [$photo->id]])
            ->assertOk()
            ->assertJsonPath('message', 'It is a red car.')
            ->assertJsonPath('conversation_id', $question->ai_conversation_id);

        $this->assertSame([$question->id], array_column($this->said('user'), 'id'));
        $this->assertCount(1, $this->said('assistant'));
        $this->assertSame(1, AiConversation::count());
        $this->assertCount(1, $this->asked[0]['images']);
    }

    public function test_a_resend_over_the_stream_is_answered_in_the_same_conversation(): void
    {
        $photo = $this->attachment('photo.jpg');
        $question = $this->sentBefore('What is this?', $photo);

        $sent = $this->streamed('What is this?', [$photo]);

        $this->assertSame('It is a red car.', $this->textOf($sent));
        $this->assertSame($question->ai_conversation_id, end($sent)['conversation_id']);
        $this->assertCount(1, $this->said('user'));
        $this->assertCount(1, $this->said('assistant'));
    }

    public function test_a_resend_of_an_answered_message_gets_the_stored_answer(): void
    {
        $this->openAi();
        $this->refusing = ['anthropic'];
        $photo = $this->attachment('photo.jpg');
        $first = $this->chat('What is this?', [$photo])->assertOk();
        [$asked, $messages, $logs] = [count($this->asked), AiConversationMessage::count(), AiExecutionLog::count()];
        $this->answer = 'Another answer';

        $this->chat('What is this?', [$photo])->assertOk()
            ->assertJsonPath('type', 'message')
            ->assertJsonPath('message', 'It is a red car.')
            ->assertJsonPath('model', 'gpt-4o')
            ->assertJsonPath('title', $first->json('title'))
            ->assertJsonPath('conversation_id', $first->json('conversation_id'))
            ->assertJsonPath('notices', [self::SWITCHED]);

        $this->assertSame([$asked, $messages, $logs], [count($this->asked), AiConversationMessage::count(), AiExecutionLog::count()]);
    }

    public function test_only_one_message_gets_a_file_sent_twice_at_once(): void
    {
        $store = app(AttachmentStore::class);
        $photo = $this->attachment('photo.jpg');
        // Both requests have seen the file unsent
        [$seen] = $store->forSending($this->user, [$photo->id]);
        $winner = $this->sentBefore('First', $photo);

        try {
            $store->attach($seen, $winner->conversation->addMessage('user', 'Second'));
            $this->fail('The file was taken twice.');
        } catch (AttachmentRejected $e) {
            $this->assertSame('not_found', $e->reason);
        }

        $this->assertSame($winner->id, $photo->fresh()->ai_conversation_message_id);
    }

    public function test_a_message_whose_file_was_taken_in_the_meantime_is_not_stored(): void
    {
        $photo = $this->attachment('photo.jpg');
        $second = $this->attachment('photo.jpg');

        foreach (['brain.api.chat', 'brain.api.chat.stream'] as $route) {
            // The classification runs between the check and the claim
            $gone = $this->attachment('photo.jpg');
            $this->app->instance(AttachmentStore::class, $this->storeLosing($gone));
            $this->app->forgetInstance(AgentOrchestrator::class);
            $body = ['message' => 'Look at these', 'attachments' => [$photo->id, $second->id, $gone->id]];

            if ($route === 'brain.api.chat') {
                $this->postJson(route($route), $body)->assertStatus(422)->assertJsonPath('reason', 'not_found');
            } else {
                $sent = $this->events($body);
                $this->assertSame(__('brain.attachments.rejected.not_found'), $this->textOf($sent));
                $this->assertSame('error', end($sent)['type']);
            }

            $this->assertSame(0, AiConversationMessage::count());
            $this->assertNull($photo->fresh()->ai_conversation_message_id, 'The other files stay unsent');
        }
    }

    public function test_a_file_that_was_just_sent_is_not_deleted(): void
    {
        $photo = $this->attachment('photo.jpg');
        // The model still says unsent, as the delete request has read it
        $read = BrainAttachment::find($photo->id);
        $this->sentBefore('What is this?', $photo);

        try {
            app(AttachmentStore::class)->delete($read);
            $this->fail('A sent file was deleted.');
        } catch (ModelNotFoundException) {
            // As for a file that is not there
        }

        $this->assertModelExists($photo);
        Storage::disk('local')->assertExists($photo->directory.'/image.jpg');
    }

    public function test_more_files_than_allowed_are_refused(): void
    {
        $this->chat('Look', array_map(fn () => $this->attachment('picture.webp'), range(1, 6)))->assertStatus(422);
        $this->assertSame(0, AiConversation::count());

        $this->expectExceptionObject(new AttachmentRejected('too_many_files', ['max' => 5]));
        app(AttachmentStore::class)->forSending($this->user, BrainAttachment::pluck('id')->all());
    }

    public function test_the_api_channel_takes_no_files(): void
    {
        $photo = $this->attachment('photo.jpg');
        $key = ApiKey::generate($this->user->id, 'Agent', ['brain:read', 'brain:write'])['key'];
        auth()->logout();

        $this->withToken($key)->postJson('/api/v1/brain/chat', ['message' => 'Look', 'attachments' => [$photo->id]])
            ->assertStatus(422)
            ->assertJsonPath('message', __('brain.attachments.not_over_api'));
        $this->assertSame(0, AiConversation::count());

        $this->withToken($key)->postJson('/api/v1/brain/chat', ['message' => 'Hello there'])->assertOk();

        $this->assertCount(4, array_unique(array_map(fn ($locale) => __('brain.attachments.not_over_api', [], $locale), ['en', 'pl', 'de', 'es'])));
    }

    public function test_with_the_feature_off_files_are_refused(): void
    {
        $photo = $this->attachment('photo.jpg');
        config(['netsendo.brain_attachments.enabled' => false]);

        $this->chat('Look', [$photo])->assertStatus(422)->assertJsonPath('reason', 'disabled');
        $this->chat('Hello there')->assertOk();
    }

    public function test_when_the_model_refuses_pictures_another_provider_answers_and_says_so(): void
    {
        $this->openAi();
        $this->refusing = ['anthropic'];

        $this->chat('What is this?', [$this->attachment('photo.jpg')])->assertOk()
            ->assertJsonPath('message', 'It is a red car.')
            ->assertJsonPath('model', 'gpt-4o')
            ->assertJsonPath('notices', [self::SWITCHED]);

        $this->assertSame(['anthropic', 'openai'], array_column($this->asked, 'provider'));
        $answer = $this->said('assistant')[0];
        $this->assertSame([self::SWITCHED], $answer->metadata['file_notices']);
        $this->assertSame('gpt-4o', $answer->model_used);
    }

    public function test_the_stream_switches_before_any_text(): void
    {
        $this->openAi();
        $this->refusing = ['anthropic'];

        $sent = $this->streamed('What is this?', [$this->attachment('photo.jpg')]);

        $this->assertSame('It is a red car.', $this->textOf($sent));
        $this->assertSame([self::SWITCHED], end($sent)['notices']);
        $this->assertSame('gpt-4o', end($sent)['model']);
        $this->assertSame(['anthropic', 'openai'], array_column($this->asked, 'provider'));
        $answer = $this->said('assistant')[0];
        $this->assertSame([[self::SWITCHED], 'gpt-4o'], [$answer->metadata['file_notices'], $answer->model_used]);
    }

    #[DataProvider('paths')]
    public function test_a_broken_candidate_is_passed_over(string $path): void
    {
        $second = $this->openAi('Second', 'gpt-broken');
        $this->openAi('Third');
        $this->refusing = ['anthropic'];
        $this->broken = ['gpt-broken' => 401];

        $this->{$path}('What is this?', [$this->attachment('photo.jpg')]);

        $this->assertSame(['anthropic', 'openai', 'openai'], array_column($this->asked, 'provider'));
        $answer = $this->said('assistant')[0];
        $this->assertSame(['It is a red car.', 'gpt-4o'], [$answer->content, $answer->model_used]);
        $this->assertSame(['Model claude-sonnet-4-5 did not accept the pictures. Model gpt-4o (Third) answered.'], $answer->metadata['file_notices']);
        $this->assertFalse(app(PictureRoute::class)->refuses($second, null));
    }

    #[DataProvider('paths')]
    public function test_a_candidate_whose_plan_rests_is_passed_over(string $path): void
    {
        $plan = $this->plan();
        $this->openAi();
        $this->refusing = ['anthropic'];
        Http::fake(['https://chatgpt.com/*' => fn () => Http::response(['error' => ['type' => 'usage_limit_reached']], 429)]);

        $this->{$path}('What is this?', [$this->attachment('photo.jpg')]);

        $this->assertSame(['anthropic', 'openai'], array_column($this->asked, 'provider'), 'The model that refused is not asked again');
        $this->assertSame([self::SWITCHED], $this->said('assistant')[0]->metadata['file_notices']);
        $this->assertSame(AiIntegration::PLAN_LIMITED, $plan->fresh()->plan_status);
        $this->assertFalse(app(PictureRoute::class)->refuses($plan, null));
    }

    #[DataProvider('paths')]
    public function test_a_resting_plan_as_the_last_candidate_says_so_itself(string $path): void
    {
        $plan = $this->plan();
        $this->refusing = ['anthropic'];
        $limits = 0;
        Http::fake(['https://chatgpt.com/*' => function () use (&$limits) {
            $limits++;

            return Http::response(['error' => ['type' => 'usage_limit_reached']], 429);
        }]);

        $result = $this->{$path}('', [$this->attachment('photo.jpg')]);

        $this->assertSame([['anthropic', 1]], $this->walk(), 'The model that refused is not asked again');
        $this->assertSame(1, $limits);
        $said = (new PlanLimitReached)->getMessage();
        $this->assertSame($said, $path === 'chat' ? $result->json('message') : $this->textOf($result));
        $this->assertSame([$said], array_column($this->said('assistant'), 'content'));

        // With the refusal remembered the walk begins at the plan and does not go back either
        $plan->fresh()->forceFill(['plan_status' => AiIntegration::PLAN_CONNECTED, 'plan_limited_until' => null])->save();
        $this->asked = [];
        $this->{$path}('', [$this->attachment('photo.jpg')]);

        $this->assertSame([[], 2], [$this->walk(), $limits]);
        $this->assertSame([$said, $said], array_column($this->said('assistant'), 'content'));
    }

    public function test_a_failed_stream_says_what_was_stored(): void
    {
        $sentence = __('brain.processing_error');

        foreach ([500, null] as $status) {
            $this->broken = $status ? ['claude-sonnet-4-5' => $status] : [];
            $this->streamed = fn () => [];

            foreach ([[$this->attachment('photo.jpg')], []] as $files) {
                $sent = $this->streamed('Tell me something about it, please', $files);

                $answer = collect($this->said('assistant'))->last();
                $this->assertSame($sentence, $answer->content);
                $this->assertSame([[
                    'done' => true,
                    'conversation_id' => $answer->ai_conversation_id,
                    'title' => $answer->conversation->title,
                    'notices' => [],
                    'message' => $sentence,
                ]], $sent);
            }
        }

        // A sentence that went out as text is not said twice, and one half said is no failure of this kind
        $this->streamed = function () {
            yield 'It is';
            throw new ProviderError('Broken', 500);
        };
        $this->assertSame([['delta' => 'It is'], ['done' => true]], $this->streamed('And how old is it, do you think, roughly?'));
        $this->streamed = null;
        $sent = $this->streamed('And which colour is it exactly, please?');
        $this->assertArrayNotHasKey('message', end($sent));
    }

    public function test_a_failed_stream_is_not_charged_for_its_pictures(): void
    {
        config(['netsendo.brain_attachments.tokens_per_image' => 1_000_000]);
        $this->broken = ['claude-sonnet-4-5' => 500];

        $this->streamed('What is this?', [$this->attachment('photo.jpg')]);

        $this->assertSame(__('brain.processing_error'), $this->said('assistant')[0]->content);
        $this->assertLessThan(1_000_000, $this->said('assistant')[0]->tokens_input);
        $this->assertLessThan(1_000_000, $this->tokensUsed());
        $this->assertLessThan(1_000_000, AiExecutionLog::where('action', 'stream_message_partial')->sole()->tokens_input);

        // One that broke off in the middle was read, pictures and all
        $this->broken = [];
        $this->streamed = function () {
            yield 'It is';
            throw new ProviderError('Broken', 500);
        };
        $this->streamed('What is this?', [$this->attachment('photo.jpg')]);

        $this->assertGreaterThan(1_000_000, $this->said('assistant')[1]->tokens_input);
    }

    #[DataProvider('paths')]
    public function test_the_text_is_answered_when_the_only_other_provider_is_broken(string $path): void
    {
        $second = $this->openAi();
        $this->refusing = ['anthropic'];
        $this->broken = ['gpt-4o' => 500];

        $this->{$path}('What is this?', [$this->attachment('photo.jpg')]);

        $this->assertSame([['anthropic', 1], ['openai', 1], ['anthropic', 0]], $this->walk());
        $answer = $this->said('assistant')[0];
        $this->assertSame(['It is a red car.', 'claude-sonnet-4-5'], [$answer->content, $answer->model_used]);
        $this->assertSame([self::NO_PICTURES], $answer->metadata['file_notices']);
        $this->assertFalse(app(PictureRoute::class)->refuses($second, null));
    }

    #[DataProvider('paths')]
    public function test_a_photo_alone_with_a_broken_provider_fails_but_the_conversation_goes_on(string $path): void
    {
        $this->openAi();
        $this->refusing = ['anthropic'];
        $this->broken = ['gpt-4o' => 500];

        $this->{$path}('', [$this->attachment('photo.jpg')]);

        $this->assertSame([['anthropic', 1], ['openai', 1]], $this->walk());
        $this->assertSame(__('brain.processing_error'), $this->said('assistant')[0]->content);

        // The refusal is remembered, so this begins at the broken one, and gets past it
        $this->asked = [];
        $this->{$path}('And which colour is it exactly, please?');

        $this->assertSame([['openai', 1], ['anthropic', 0]], $this->walk());
        $answer = $this->said('assistant')[1];
        $this->assertSame(['It is a red car.', [self::NO_PICTURES]], [$answer->content, $answer->metadata['file_notices']]);

        // Once the other one works again it gets the pictures
        [$this->asked, $this->broken] = [[], []];
        $this->{$path}('And how old is it, do you think, roughly?');

        $this->assertSame([['openai', 1]], $this->walk());
    }

    #[DataProvider('paths')]
    public function test_an_error_of_the_chosen_model_is_not_passed_on(string $path): void
    {
        $this->openAi();
        $this->broken = ['claude-sonnet-4-5' => 500];

        $this->{$path}('What is this?', [$this->attachment('photo.jpg')]);

        $this->assertSame([['anthropic', 1], ['anthropic', 0]], $this->walk());
        $this->assertSame(__('brain.processing_error'), $this->said('assistant')[0]->content);
        $this->assertFalse(app(PictureRoute::class)->refuses($this->anthropic, null), 'It was broken, not blind');
    }

    /** @return array<string, array{string, ?int, bool}> no status is a time-out */
    public static function unclearRefusals(): array
    {
        return [
            'chat 404' => ['chat', 404, true], 'chat 500' => ['chat', 500, false], 'chat time-out' => ['chat', null, false],
            'stream 404' => ['streamed', 404, true], 'stream 500' => ['streamed', 500, false], 'stream time-out' => ['streamed', null, false],
        ];
    }

    #[DataProvider('unclearRefusals')]
    public function test_a_chosen_model_that_fails_only_with_pictures_answers_the_text(string $path, ?int $status, bool $remembered): void
    {
        $this->openAi();
        $this->refusing = ['anthropic'];
        $this->refusalStatus = $status;
        $notice = 'Model claude-sonnet-4-5 did not accept the pictures, so this answer comes from the text alone.';

        $result = $this->{$path}('What is this?', [$this->attachment('photo.jpg')]);

        $this->assertSame([['anthropic', 1], ['anthropic', 0]], $this->walk());
        $this->assertStringContainsString(ConversationFiles::PICTURES_NOT_SENT, $this->asked[1]['text']);
        $answer = $this->said('assistant')[0];
        $this->assertSame(['It is a red car.', 'claude-sonnet-4-5', [$notice]], [$answer->content, $answer->model_used, $answer->metadata['file_notices']]);
        $this->assertSame([$notice], $path === 'chat' ? $result->json('notices') : end($result)['notices']);
        $this->assertSame($remembered, app(PictureRoute::class)->refuses($this->anthropic, null));

        // The next question goes straight to the other one, or to the chosen one again when its error may have passed
        $this->refusing = [];
        $this->asked = [];
        $this->{$path}('And which colour is it exactly, please?');
        $this->assertSame([[$remembered ? 'openai' : 'anthropic', 1]], $this->walk());
    }

    #[DataProvider('paths')]
    public function test_a_bad_key_and_a_limit_get_no_second_try(string $path): void
    {
        $this->openAi();

        foreach ([401, 429] as $status) {
            $this->asked = [];
            $this->broken = ['claude-sonnet-4-5' => $status];
            $this->{$path}('What is this?', [$this->attachment('photo.jpg')]);

            $this->assertCount(1, $this->asked);
            $this->assertNotEmpty($this->asked[0]['images']);
        }
    }

    #[DataProvider('paths')]
    public function test_when_the_second_try_fails_too_the_first_error_is_the_answer(string $path): void
    {
        $this->openAi();
        $this->restingPlan();
        $asked = 0;
        // Http::fake() asks the newest fake last, so the resting one is replaced
        AiIntegration::where('provider', AiIntegration::CHATGPT_PLAN)->sole()->forceFill(['plan_status' => AiIntegration::PLAN_CONNECTED, 'plan_limited_until' => null])->save();
        Http::swap(new Factory);
        Http::preventStrayRequests();
        Http::fake([
            'https://chatgpt.com/*' => function () use (&$asked) {
                return ++$asked === 1 ? Http::response('', 500) : Http::response(['error' => ['type' => 'usage_limit_reached']], 429);
            },
            'api.anthropic.com/*' => fn (Request $request) => $this->reply('anthropic', $request->data()),
        ]);

        $this->{$path}('What is this?', [$this->attachment('photo.jpg')]);

        $this->assertSame(2, $asked);
        $this->assertSame([], $this->walk(), 'The stand-in is not asked after the second try');
        $this->assertSame([__('ai.chatgpt_plan.errors.temporary')], array_column($this->said('assistant'), 'content'));
    }

    /** @return array<string, array{string}> */
    public static function paths(): array
    {
        return ['chat' => ['chat'], 'stream' => ['streamed']];
    }

    /** @return list<array{string, int}> who was asked, and with how many pictures */
    private function walk(): array
    {
        return array_map(fn ($asked) => [$asked['provider'], count($asked['images'])], $this->asked);
    }

    public function test_with_one_provider_a_text_question_is_answered_without_pictures(): void
    {
        $this->sentBefore('What is this?', $this->attachment('photo.jpg'))->conversation->addMessage('assistant', 'A car.');
        $this->refusing = ['anthropic'];
        $question = 'Write me a subject line for a newsletter';

        $this->chat($question)->assertOk()
            ->assertJsonPath('message', 'It is a red car.')
            ->assertJsonPath('notices', [self::NO_PICTURES]);

        $this->assertSame([1, 0], array_map(fn ($asked) => count($asked['images']), $this->asked));
        $this->assertStringNotContainsString(ConversationFiles::PICTURES_NOT_SENT, $this->asked[0]['text']);
        $last = collect(json_decode($this->asked[1]['text'], true))->last();
        $this->assertSame(['role' => 'user', 'content' => $question."\n".ConversationFiles::PICTURES_NOT_SENT], $last);
        $this->assertSame($question, $this->said('user')[1]->content);

        // The stream remembers the refusal and leaves the pictures out at once
        $sent = $this->streamed('Write me another subject line for it');
        $this->assertCount(3, $this->asked);
        $this->assertSame([], $this->asked[2]['images']);
        $this->assertStringContainsString(ConversationFiles::PICTURES_NOT_SENT, $this->asked[2]['text']);
        $this->assertSame([self::NO_PICTURES], end($sent)['notices']);
    }

    public function test_with_one_provider_a_photo_alone_gets_the_plain_sentence(): void
    {
        $this->refusing = ['anthropic'];
        $sentence = __('brain.attachments.no_model_reads_pictures');
        $before = $this->tokensUsed();

        $this->chat(null, [$this->attachment('photo.jpg')])->assertOk()
            ->assertJsonPath('type', 'message')
            ->assertJsonPath('message', $sentence);
        $sent = $this->streamed('', [$this->attachment('photo.jpg')]);

        $this->assertSame($sentence, $this->textOf($sent));
        $this->assertNotNull(end($sent)['conversation_id']);
        foreach ($this->said('assistant') as $answer) {
            $this->assertSame([$sentence, 0, 0], [$answer->content, $answer->tokens_input, $answer->tokens_output]);
        }
        $this->assertCount(2, $this->said('assistant'));
        $this->assertSame(0, (int) AiExecutionLog::whereIn('action', ['process_message', 'stream_message'])->sum('tokens_input'));
        // The title is a call of its own
        $this->assertSame($before + 15 * count($this->titled), $this->tokensUsed());
    }

    public function test_a_plan_limit_still_hands_over_to_the_stand_in_with_the_pictures(): void
    {
        $plan = $this->restingPlan();
        $photo = $this->attachment('photo.jpg');

        $this->chat('What is this?', [$photo])->assertOk()
            ->assertJsonPath('message', 'It is a red car.')
            ->assertJsonPath('model', 'claude-sonnet-4-5')
            ->assertJsonPath('notices', []);

        $this->assertSame([[$this->base64($photo)]], array_column($this->asked, 'images'));
        $this->assertFalse(app(PictureRoute::class)->refuses($plan, 'gpt-5.5'));
    }

    public function test_a_resting_plan_is_not_remembered_when_its_stand_in_refuses_the_pictures(): void
    {
        $this->openAi();
        $this->refusing = ['anthropic'];
        $route = app(PictureRoute::class);

        foreach (['chat', 'streamed'] as $path) {
            AiIntegration::where('provider', AiIntegration::CHATGPT_PLAN)->delete();
            cache()->flush();
            $this->asked = [];
            $plan = $this->restingPlan();

            $this->{$path}('What is this?', [$this->attachment('photo.jpg')]);

            $this->assertSame(['anthropic', 'openai'], array_column($this->asked, 'provider'), $path);
            $this->assertFalse($route->refuses($plan, 'gpt-5.5'), $path);
            $this->assertTrue($route->refuses($this->anthropic, null), $path);
            $answer = collect($this->said('assistant'))->last();
            $this->assertSame(['It is a red car.', 'gpt-4o', [self::SWITCHED]], [$answer->content, $answer->model_used, $answer->metadata['file_notices']]);
        }
    }

    public function test_the_stand_in_of_a_resting_plan_answers_the_text_when_nobody_takes_the_pictures(): void
    {
        $this->restingPlan();
        $this->refusing = ['anthropic'];

        $this->chat('What is this?', [$this->attachment('photo.jpg')])->assertOk()
            ->assertJsonPath('message', 'It is a red car.')
            ->assertJsonPath('notices', [self::NO_PICTURES]);

        $this->assertSame([1, 0], array_map(fn ($asked) => count($asked['images']), $this->asked));
    }

    public function test_an_answer_about_pictures_clears_an_earlier_refusal(): void
    {
        $route = app(PictureRoute::class);

        foreach (['chat', 'streamed'] as $path) {
            // With nobody else and no text the model is asked in spite of the refusal
            $route->remember($this->anthropic, null);
            $this->{$path}('', [$this->attachment('photo.jpg')]);
            $this->assertFalse($route->refuses($this->anthropic, null), $path);
        }

        // An answer without pictures says nothing about them
        AiConversation::query()->update(['status' => 'archived']);
        $route->remember($this->anthropic, null);
        $this->chat('Hello there')->assertOk();
        $this->assertTrue($route->refuses($this->anthropic, null));
    }

    public function test_the_stream_estimate_counts_pictures_not_base64(): void
    {
        $photo = $this->attachment('photo.jpg');
        // Noise does not compress, so this is a real photo of more than 100 KB
        $noise = imagecreatetruecolor(500, 400);
        for ($x = 0; $x < 500; $x++) {
            for ($y = 0; $y < 400; $y++) {
                imagesetpixel($noise, $x, $y, random_int(0, 0xFFFFFF));
            }
        }
        imagejpeg($noise, $photo->absolutePath('image.jpg'), 85);
        $this->assertGreaterThan(100 * 1024, filesize($photo->absolutePath('image.jpg')));

        $this->streamed('What is this?', [$photo]);

        $tokens = $this->said('assistant')[0]->tokens_input;
        $this->assertLessThan(5000, $tokens);
        $this->assertGreaterThanOrEqual(config('netsendo.brain_attachments.tokens_per_image'), $tokens);
    }

    public function test_after_files_only_the_next_short_message_is_classified(): void
    {
        $this->answer = 'A business card. What shall I do with it?';

        // The same message is not classified twice, so each path has its own
        foreach (['chat' => 'add her to the CRM', 'streamed' => 'write her an email'] as $path => $next) {
            $this->classified = [];
            $this->{$path}('', [$this->attachment('photo.jpg')]);

            $this->assertArrayNotHasKey('awaiting_continuation', AiConversation::sole()->context ?? [], $path);

            $this->chat($next)->assertOk();
            $this->assertCount(1, $this->classified, $path);
        }
    }

    public function test_the_intent_question_names_the_files(): void
    {
        $this->chat('What is this?', [$this->attachment('photo.jpg')])->assertOk();

        $this->assertCount(1, $this->classified);
        $this->assertStringContainsString("NEW USER MESSAGE:\nWhat is this?\n[Attached files: photo.jpg (image)]\n", $this->classified[0]);

        $this->chat('And which colour is it exactly, please?')->assertOk();
        $this->assertStringContainsString("user: What is this?\n[Attached files: photo.jpg (image)]\n", $this->classified[1]);
        $this->assertStringContainsString("NEW USER MESSAGE:\nAnd which colour is it exactly, please?\n\n", $this->classified[1]);
    }

    public function test_notices_about_cut_files_are_stored_with_the_answer(): void
    {
        $pdf = $this->pdf(['pages' => 240, 'pages_read' => 100]);

        $notices = $this->chat('Summarise this', [$pdf])->assertOk()->json('notices');

        $this->assertSame($notices, $this->said('assistant')[0]->metadata['file_notices']);
        $this->assertStringContainsString('100', $notices[0]);
        $this->assertStringContainsString('240', $notices[0]);
    }

    public function test_an_empty_stream_is_a_failed_request(): void
    {
        foreach ([[], [" \n"]] as $texts) {
            $this->streamed = fn () => $texts;

            $sent = $this->streamed('What is this?', [$this->attachment('photo.jpg')]);

            $answer = collect($this->said('assistant'))->last();
            $this->assertSame(__('brain.processing_error'), $answer->content);
            $this->assertFalse($answer->metadata['completed']);
            $this->assertArrayNotHasKey('model', end($sent));
        }
        // The second message carries both photos; its stream had begun, so it is not asked for again
        $this->assertSame([['anthropic', 1], ['anthropic', 0], ['anthropic', 2]], $this->walk());
        $this->assertSame(0, AiExecutionLog::where('action', 'stream_message')->count());
    }

    public function test_a_half_said_answer_is_not_begun_again_by_another_provider(): void
    {
        $this->openAi();
        $this->streamed = function () {
            yield 'It is';
            throw new ProviderError('Broken', 400);
        };

        $this->assertSame('It is', $this->textOf($this->streamed('What is this?', [$this->attachment('photo.jpg')])));

        $this->assertCount(1, $this->asked);
        $this->assertSame('It is', $this->said('assistant')[0]->content);
    }

    public function test_the_pictures_are_in_no_log_and_no_column(): void
    {
        $photo = $this->attachment('photo.jpg');
        $image = $this->base64($photo);
        $part = substr($image, 200, 60);
        // Some servers repeat the request in their answer
        $this->refusal = "Invalid image_url: data:image/jpeg;base64,{$image}";
        $this->refusing = ['anthropic'];
        $logged = [];
        Log::listen(function ($line) use (&$logged) {
            $logged[] = $line->message.json_encode($line->context, JSON_UNESCAPED_SLASHES);
        });

        $this->chat('What is this?', [$photo])->assertOk();
        $this->refusing = ['anthropic', 'everything'];
        $this->chat('And which colour is it exactly, please?')->assertOk()->assertJsonPath('type', 'error');
        $this->streamed('And how old is it, do you think, roughly?');

        $this->assertNotEmpty($logged);
        $this->assertStringNotContainsString($part, implode("\n", $logged));
        $this->assertStringContainsString('Invalid image_url', implode("\n", $logged));
        foreach (['ai_conversation_messages', 'ai_conversations', 'ai_execution_logs', 'ai_brain_activity_logs', 'brain_attachments'] as $table) {
            $rows = json_encode(DB::table($table)->get(), JSON_UNESCAPED_SLASHES);
            $this->assertStringNotContainsString($part, str_replace('\\', '', $rows), $table);
        }
    }

    // --- The fakes -----------------------------------------------------------------------------

    /** What a provider answers to a plain request. */
    private function reply(string $provider, array $data)
    {
        try {
            $text = $this->respond($provider, $data, false);
        } catch (ProviderError $e) {
            if ($e->status === null) {
                throw new ConnectionException($e->getMessage());
            }

            return Http::response(['error' => ['message' => $e->getMessage()]], $e->status);
        }

        return Http::response($provider === 'anthropic'
            ? ['content' => [['type' => 'text', 'text' => $text]], 'usage' => ['input_tokens' => 10, 'output_tokens' => 5]]
            : ['choices' => [['message' => ['content' => $text]]], 'usage' => ['prompt_tokens' => 10, 'completion_tokens' => 5]]);
    }

    /** Keeps what was asked. Classifications and titles are not counted as answers. */
    private function respond(string $provider, array $data, bool $stream): string
    {
        $content = $data['messages'][0]['content'];
        $blocks = is_string($content) ? [['type' => 'text', 'text' => $content]] : $content;
        $text = collect($blocks)->firstWhere('type', 'text')['text'];
        $images = collect($blocks)->where('type', '!=', 'text')
            ->map(fn ($block) => $block['source']['data'] ?? explode('base64,', $block['image_url']['url'])[1])->values()->all();

        if (str_contains($text, "Classify the user's intent")) {
            $this->classified[] = $text;

            return self::PLAIN;
        }

        if (str_contains($text, 'Generate a SHORT title')) {
            $this->titled[] = $text;

            return 'A photo';
        }

        $this->asked[] = compact('provider', 'text', 'images', 'stream');

        if (in_array('everything', $this->refusing, true)) {
            throw new ProviderError($this->refusal, 500);
        }

        if (isset($this->broken[$data['model']])) {
            throw new ProviderError('Broken', $this->broken[$data['model']]);
        }

        if ($images !== [] && in_array($provider, $this->refusing, true)) {
            throw new ProviderError($this->refusal, $this->refusalStatus);
        }

        return $this->answer;
    }

    /** Streams go to cURL, past Http::fake(), so that one method of the providers is replaced */
    private function streamingService(): AiService
    {
        $stream = function (string $provider, array $data): Generator {
            try {
                $text = $this->respond($provider, $data, true);
            } catch (ProviderError $e) {
                // As the real one says it
                throw new ProviderError("Streaming request failed with HTTP {$e->status}", $e->status);
            }

            foreach ($this->streamed ? ($this->streamed)() : str_split($text, 6) as $part) {
                yield 'data: '.json_encode($provider === 'anthropic'
                    ? ['type' => 'content_block_delta', 'delta' => ['text' => $part]]
                    : ['choices' => [['delta' => ['content' => $part]]]]);
            }
        };

        return new class($stream) extends AiService
        {
            public function __construct(private Closure $stream) {}

            public function getProvider(AiIntegration $integration): AiProviderInterface
            {
                $provider = match ($integration->provider) {
                    'anthropic' => new class($this->stream) extends AnthropicProvider
                    {
                        public function __construct(private Closure $stream) {}

                        protected function makeStreamingRequest(string $url, array $data, array $headers = [], int $timeout = 120): Generator
                        {
                            yield from ($this->stream)('anthropic', $data);
                        }
                    },
                    'openai' => new class($this->stream) extends OpenAiProvider
                    {
                        public function __construct(private Closure $stream) {}

                        protected function makeStreamingRequest(string $url, array $data, array $headers = [], int $timeout = 120): Generator
                        {
                            yield from ($this->stream)('openai', $data);
                        }
                    },
                    default => null,
                };

                return $provider?->setIntegration($integration) ?? parent::getProvider($integration);
            }
        };
    }

    /** A store whose last file is deleted by another request right before it is claimed */
    private function storeLosing(BrainAttachment $gone): AttachmentStore
    {
        $store = $this->app->build(AttachmentStore::class);
        $losing = Mockery::mock($store);
        $losing->shouldReceive('attach')->andReturnUsing(function ($files, $message) use ($store, $gone) {
            $store->delete($gone);
            $store->attach($files, $message);
        });

        return $losing;
    }

    private function openAi(string $name = 'OpenAI', string $model = 'gpt-4o'): AiIntegration
    {
        return AiIntegration::create([
            'provider' => 'openai', 'name' => $name, 'api_key' => 'sk-test', 'default_model' => $model, 'is_active' => true,
        ]);
    }

    /** The plan works for the conversation until it is asked, and then has reached its limit */
    private function restingPlan(): AiIntegration
    {
        $plan = $this->plan();
        AiBrainSettings::getForUser($this->user->id)->update([
            'model_routing' => ['conversation' => ['integration_id' => $plan->id, 'model' => 'gpt-5.5']],
        ]);
        Http::fake(['https://chatgpt.com/*' => fn () => Http::response(['error' => ['type' => 'usage_limit_reached']], 429)]);

        return $plan;
    }

    // --- The chat ------------------------------------------------------------------------------

    /** @param  list<BrainAttachment>  $files */
    private function chat(?string $message, array $files = [], ?int $conversationId = null): TestResponse
    {
        return $this->postJson(route('brain.api.chat'), $this->body($message, $files) + ['conversation_id' => $conversationId]);
    }

    /**
     * @param  list<BrainAttachment>  $files
     * @return list<array<string, mixed>> what the browser receives
     */
    private function streamed(?string $message, array $files = []): array
    {
        return $this->events($this->body($message, $files));
    }

    private function body(?string $message, array $files): array
    {
        return ['message' => $message] + ($files === [] ? [] : ['attachments' => array_map(fn ($file) => $file->id, $files)]);
    }

    /** @return list<array<string, mixed>> */
    private function events(array $body): array
    {
        // The route ends the innermost output buffer, which has to be ours
        $sent = '';
        ob_start(function (string $chunk) use (&$sent) {
            $sent .= $chunk;

            return '';
        });
        ob_start();
        $this->postJson(route('brain.api.chat.stream'), $body)->assertOk()->baseResponse->sendContent();
        ob_end_clean();

        return array_map(fn (string $line) => json_decode(substr($line, 6), true), array_values(array_filter(explode("\n\n", $sent))));
    }

    private function textOf(array $events): string
    {
        return implode('', array_column($events, 'delta'));
    }

    /** @return list<AiConversationMessage> */
    private function said(string $role): array
    {
        return AiConversationMessage::where('role', $role)->orderBy('id')->get()->all();
    }

    private function tokensUsed(): int
    {
        return (int) AiBrainSettings::where('user_id', $this->user->id)->value('tokens_used_today');
    }

    /** A message sent with its file whose answer never came */
    private function sentBefore(string $text, BrainAttachment $file): AiConversationMessage
    {
        $message = AiConversation::getOrCreateActive($this->user->id)->addMessage('user', $text);
        app(AttachmentStore::class)->attach(collect([$file]), $message);

        return $message;
    }

    private function attachment(string $fixture): BrainAttachment
    {
        return app(AttachmentStore::class)->store($this->user, $this->fixture($fixture), $fixture, 'web');
    }

    /** A PDF row with its file, so these tests do not need poppler */
    private function pdf(array $columns): BrainAttachment
    {
        $directory = BrainAttachment::ROOT.'/'.$this->user->id.'/pdf';
        Storage::disk('local')->put($directory.'/file.pdf', file_get_contents($this->fixture('three-pages.pdf')));
        for ($page = 1; $page <= $columns['pages_read']; $page++) {
            Storage::disk('local')->put($directory.sprintf('/text-%03d.txt', $page), "Page {$page}");
        }

        return BrainAttachment::create($columns + [
            'user_id' => $this->user->id, 'channel' => 'web', 'kind' => BrainAttachment::KIND_PDF,
            'original_name' => 'report.pdf', 'size' => 1354, 'pages_rendered' => 0, 'directory' => $directory,
        ]);
    }

    private function fixture(string $name): string
    {
        return base_path('tests/Fixtures/brain-attachments/'.$name);
    }

    private function base64(BrainAttachment $photo): string
    {
        return base64_encode((string) file_get_contents($photo->absolutePath('image.jpg')));
    }
}
