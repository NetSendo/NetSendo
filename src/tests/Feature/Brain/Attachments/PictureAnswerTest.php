<?php

namespace Tests\Feature\Brain\Attachments;

use App\Models\AiBrainSettings;
use App\Models\AiIntegration;
use App\Models\User;
use App\Services\AI\ChatGptPlan\PlanLimitReached;
use App\Services\AI\ChatGptPlan\PlanSignInRequired;
use App\Services\AI\ProviderError;
use App\Services\Brain\Attachments\ConversationFiles;
use App\Services\Brain\Attachments\PictureAnswer;
use App\Services\Brain\Attachments\PictureRoute;
use ArrayObject;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Ai\ChatGptPlan\Concerns\FakesChatGptPlan;
use Tests\Feature\Concerns\ActivatesGold;
use Tests\TestCase;

class PictureAnswerTest extends TestCase
{
    use ActivatesGold;
    use FakesChatGptPlan;
    use RefreshDatabase;

    private const PICTURE = ['mime' => 'image/jpeg', 'data' => 'cGljdHVyZQ=='];

    private const NO_PICTURES = 'None of the connected models accepted the pictures, so this answer comes from the text alone.';

    private const CHOSEN_WITHOUT = 'Model gpt-x did not accept the pictures, so this answer comes from the text alone.';

    private AiBrainSettings $settings;

    private PictureRoute $route;

    protected function setUp(): void
    {
        parent::setUp();

        $this->settings = AiBrainSettings::getForUser(User::factory()->create()->id);
        $this->route = app(PictureRoute::class);
    }

    public function test_without_pictures_nothing_changes(): void
    {
        $chosen = $this->integration('openai');
        $this->integration('anthropic');
        $this->route->remember($chosen, 'gpt-x');

        $answer = $this->start($chosen, 'gpt-x', new ConversationFiles([], [], ['a.pdf is no longer available.'], true));

        $this->assertPair($chosen, 'gpt-x', $answer);
        $this->assertFalse($answer->retryAfter(new ProviderError('x', 400)));
        $this->assertPair($chosen, 'gpt-x', $answer);
        $this->assertSame([], $answer->images());
        $this->assertFalse($answer->nothingReadsPictures());
        $this->assertSame(['a.pdf is no longer available.'], $answer->notices());
        $this->assertFalse($answer->picturesDropped());
    }

    public function test_a_refusal_moves_to_the_stand_in_then_to_the_other_providers(): void
    {
        $first = $this->integration('openai');
        $standIn = $this->integration('anthropic');
        $last = $this->integration('gemini');
        $this->settings->update(['preferred_integration_id' => $standIn->id, 'preferred_model' => null]);

        $this->assertSame(
            [[$last->id, 'gemini-model'], [$standIn->id, null], [$first->id, null]],
            array_map(fn ($pair) => [$pair[0]->id, $pair[1]], $this->route->candidates($last, 'gemini-model', $this->settings)),
            'A default model is the same model by name and without one',
        );

        $answer = $this->start($last, null, $this->pictures());

        $this->assertPair($last, null, $answer);
        $this->assertTrue($answer->retryAfter($this->refusal()));
        $this->assertPair($standIn, null, $answer);
        $this->assertSame([self::PICTURE], $answer->images());
        $this->assertTrue($answer->retryAfter($this->refusal()));
        $this->assertPair($first, null, $answer);
        $this->assertFalse($answer->retryAfter($this->refusal()), 'Each is asked once');
    }

    public function test_a_refusal_is_remembered_for_a_day_and_skipped_next_time(): void
    {
        $chosen = $this->integration('openai');
        $standIn = $this->integration('anthropic');
        $this->start($chosen, 'gpt-x', $this->pictures())->retryAfter($this->refusal());

        $this->assertTrue($this->route->refuses($chosen, 'gpt-x'));
        $this->assertFalse($this->route->refuses($chosen, null), 'Another model of the same provider');
        $this->assertFalse($this->route->refuses($standIn, 'gpt-x'), 'The same model at another provider');

        $this->route->remember($chosen, null);
        $this->assertTrue($this->route->refuses($chosen, 'openai-model'));

        $answer = $this->start($chosen, 'gpt-x', $this->pictures());
        $this->assertPair($standIn, null, $answer);
        $this->assertSame(['Model gpt-x did not accept the pictures. Model anthropic-model (My anthropic) answered.'], $answer->notices());

        $this->travel(25)->hours();
        $this->assertPair($chosen, 'gpt-x', $this->start($chosen, 'gpt-x', $this->pictures()));
    }

    public function test_remembered_refusals_are_skipped_along_the_whole_walk(): void
    {
        $chosen = $this->integration('openai');
        $refusing = $this->integration('anthropic');
        $last = $this->integration('gemini');
        $this->route->remember($refusing, null);

        $answer = $this->start($chosen, null, $this->pictures());

        $this->assertPair($chosen, null, $answer);
        $this->assertTrue($answer->retryAfter($this->refusal()));
        $this->assertPair($last, null, $answer);
    }

    public function test_when_all_are_remembered_the_text_is_answered_at_once(): void
    {
        $chosen = $this->integration('openai');
        $other = $this->integration('anthropic');
        $this->route->remember($chosen, null);
        $this->route->remember($other, null);

        $answer = $this->start($chosen, null, $this->pictures(answerable: true));

        $this->assertPair($chosen, null, $answer);
        $this->assertSame([], $answer->images());
        $this->assertTrue($answer->picturesDropped());
        $this->assertSame([self::NO_PICTURES], $answer->notices());
        $this->assertFalse($answer->retryAfter($this->refusal()));
        $this->assertFalse($answer->nothingReadsPictures());
    }

    public function test_when_all_are_remembered_and_there_is_no_text_the_chosen_one_gets_one_try(): void
    {
        $chosen = $this->integration('openai');
        $other = $this->integration('anthropic');
        $this->route->remember($chosen, null);
        $this->route->remember($other, null);

        $answer = $this->start($chosen, null, $this->pictures());

        $this->assertPair($chosen, null, $answer);
        $this->assertSame([self::PICTURE], $answer->images());
        $this->assertFalse($answer->nothingReadsPictures());
        $this->assertFalse($answer->retryAfter($this->refusal()));
        $this->assertTrue($answer->nothingReadsPictures());
    }

    public function test_an_error_that_is_not_about_pictures_is_left_alone(): void
    {
        $chosen = $this->integration('openai');
        $this->integration('anthropic');
        $answer = $this->start($chosen, null, $this->pictures(answerable: true));

        foreach ([401, 402, 403, 429] as $status) {
            $this->assertFalse($answer->retryAfter(new ProviderError('No', $status)));
        }
        $this->assertFalse($answer->retryAfter(new PlanLimitReached));
        $this->assertFalse($answer->retryAfter(new PlanSignInRequired));

        $this->assertPair($chosen, null, $answer);
        $this->assertFalse($this->route->refuses($chosen, null));
        $this->assertFalse($answer->nothingReadsPictures());
        $this->assertFalse($answer->triedWithoutPictures());
        $this->assertSame([], $answer->notices());
    }

    public function test_another_error_of_the_chosen_model_gets_one_try_without_the_pictures(): void
    {
        // Only a "not found" that went away without the pictures was about them. The others may be
        // gone in a minute, and remembering them would send a day of pictures to another provider.
        foreach ([[404, true], [408, false], [500, false], [503, false], [null, false]] as [$status, $remembered]) {
            cache()->flush();
            $lines = $this->warnings();
            $chosen = $this->integration('openai');
            $this->integration('anthropic');
            $answer = $this->start($chosen, 'gpt-x', $this->pictures(answerable: true));

            $this->assertTrue($answer->retryAfter(new ProviderError('Broken', $status)));

            $this->assertPair($chosen, 'gpt-x', $answer);
            $this->assertSame([], $answer->images());
            $this->assertTrue($answer->picturesDropped());
            $this->assertTrue($answer->triedWithoutPictures());
            $this->assertSame([self::CHOSEN_WITHOUT], $answer->notices());
            $this->assertFalse($this->route->refuses($chosen, 'gpt-x'), 'Known only once the text was answered');
            $this->assertFalse($answer->retryAfter(new ProviderError('Broken', $status)), 'One more try, not two');

            $answer->answered();
            $this->assertSame($remembered, $this->route->refuses($chosen, 'gpt-x'));
            $this->assertSame([[$status, $remembered, true]], array_map(
                fn (array $line) => [$line['context']['status'], $line['context']['remembered'], $line['context']['second_try']],
                $lines->getArrayCopy(),
            ));

            $next = $this->start($chosen, 'gpt-x', $this->pictures(answerable: true));
            $this->assertSame([self::PICTURE], $next->images());
            $this->assertSame($remembered, $next->model() !== 'gpt-x');
            AiIntegration::query()->delete();
        }
    }

    public function test_a_photo_alone_gets_no_try_without_the_pictures(): void
    {
        $answer = $this->start($this->integration('openai'), null, $this->pictures());

        $this->assertFalse($answer->retryAfter(new ProviderError('Down', 500)));
        $this->assertSame([self::PICTURE], $answer->images());
    }

    public function test_a_request_that_was_too_large_moves_on_but_is_not_remembered(): void
    {
        $lines = $this->warnings();
        $chosen = $this->integration('openai');
        $other = $this->integration('anthropic');
        $answer = $this->start($chosen, null, $this->pictures(answerable: true));

        $this->assertTrue($answer->retryAfter(new ProviderError('Too large', 413)));
        $this->assertPair($other, null, $answer);
        $this->assertTrue($answer->retryAfter(new ProviderError('Too large', 413)));
        $this->assertTrue($answer->picturesDropped());

        $this->assertFalse($this->route->refuses($chosen, null));
        $this->assertFalse($this->route->refuses($other, null));
        $this->assertSame([
            ['integration_id' => $chosen->id, 'model' => 'openai-model', 'status' => 413, 'error' => 'Too large', 'remembered' => false, 'second_try' => false],
            ['integration_id' => $other->id, 'model' => 'anthropic-model', 'status' => 413, 'error' => 'Too large', 'remembered' => false, 'second_try' => false],
        ], array_column($lines->getArrayCopy(), 'context'));
    }

    public function test_what_is_decided_about_pictures_is_logged(): void
    {
        $lines = $this->warnings();
        $chosen = $this->integration('openai');
        $answer = $this->start($chosen, 'gpt-x', $this->pictures(answerable: true));
        $answer->retryAfter(new ProviderError(str_repeat('no pictures ', 100), 400));
        $answer->retryAfter(new ProviderError('Something secret', 500));

        $answer = $this->start($chosen, 'gpt-y', $this->pictures(answerable: true));
        $answer->retryAfter(new ProviderError('No endpoints found', 404));
        $this->assertCount(2, $lines, 'Nothing is known before the second try has answered');
        $answer->answered();

        $this->assertSame([
            [
                'message' => 'Brain: a model turned the pictures down.',
                'context' => ['integration_id' => $chosen->id, 'model' => 'gpt-x', 'status' => 400, 'error' => mb_substr(str_repeat('no pictures ', 100), 0, 200), 'remembered' => true, 'second_try' => false],
            ],
            [
                'message' => 'Brain: a model asked only for the pictures failed and was passed over.',
                'context' => ['integration_id' => $chosen->id, 'model' => 'openai-model', 'exception' => ProviderError::class, 'status' => 500],
            ],
            [
                'message' => 'Brain: a model turned the pictures down.',
                'context' => ['integration_id' => $chosen->id, 'model' => 'gpt-y', 'status' => 404, 'error' => 'No endpoints found', 'remembered' => true, 'second_try' => true],
            ],
        ], $lines->getArrayCopy());
    }

    public function test_a_lonely_chosen_model_is_asked_with_pictures_again_after_an_hour(): void
    {
        config(['netsendo.brain_attachments.refusal_retry_minutes' => 60]);
        $chosen = $this->integration('openai');
        $other = $this->integration('anthropic');
        $this->route->remember($chosen, null);
        $start = fn () => $this->start($chosen, null, $this->pictures(answerable: true));

        $this->travel(59)->minutes();
        $this->route->remember($other, null);
        $this->assertTrue($start()->picturesDropped());

        $this->travel(1)->minutes();
        $answer = $start();
        $this->assertPair($chosen, null, $answer);
        $this->assertSame([self::PICTURE], $answer->images());
        $this->assertSame([], $answer->notices());

        // Refused again: the text is answered alone and the hour starts anew
        $this->assertTrue($answer->retryAfter($this->refusal()));
        $this->assertPair($chosen, null, $answer);
        $this->assertSame([self::NO_PICTURES], $answer->notices());
        $this->travel(59)->minutes();
        $this->assertTrue($start()->picturesDropped());

        $this->travel(1)->minutes();
        $start()->answered();
        $this->assertFalse($this->route->refuses($chosen, null));

        // With somebody else to ask the day stays
        $this->route->remember($chosen, null);
        $this->route->forget($other, null);
        $this->travel(2)->hours();
        $this->assertPair($other, null, $start());
    }

    public function test_the_switch_is_said_under_the_answer(): void
    {
        $chosen = $this->integration('openai');
        $this->plan();
        $answer = $this->start($chosen, 'gpt-x', $this->pictures(notices: ['a.pdf is no longer available.']));
        $answer->retryAfter($this->refusal());

        $this->assertSame([
            'a.pdf is no longer available.',
            'Model gpt-x did not accept the pictures. Model gpt-5.5 (ChatGPT plan) (ChatGPT) answered.',
        ], $answer->notices());

        app()->setLocale('pl');
        $this->assertSame('Model gpt-x nie przyjął obrazów. Odpowiedział model gpt-5.5 (ChatGPT plan) (ChatGPT).', $answer->notices()[1]);
    }

    public function test_with_no_other_provider_and_text_the_pictures_are_dropped(): void
    {
        $chosen = $this->integration('openai');
        $other = $this->integration('anthropic');
        $answer = $this->start($chosen, 'openai-model', $this->pictures(answerable: true));

        $this->assertTrue($answer->retryAfter($this->refusal()));
        $this->assertPair($other, null, $answer);
        $this->assertFalse($answer->picturesDropped());
        $this->assertTrue($answer->retryAfter($this->refusal()));

        $this->assertTrue($answer->picturesDropped());
        $this->assertPair($chosen, 'openai-model', $answer);
        $this->assertSame([], $answer->images());
        $this->assertSame([self::NO_PICTURES], $answer->notices());
        $this->assertFalse($answer->nothingReadsPictures());
        $this->assertFalse($answer->retryAfter($this->refusal()), 'Nothing is left to drop');
    }

    public function test_with_no_other_provider_and_only_pictures_nothing_reads_them(): void
    {
        $chosen = $this->integration('openai');
        $this->integration('anthropic');
        $answer = $this->start($chosen, null, $this->pictures());

        $this->assertTrue($answer->retryAfter($this->refusal()));
        $this->assertFalse($answer->retryAfter($this->refusal()));

        $this->assertTrue($answer->nothingReadsPictures());
        $this->assertFalse($answer->picturesDropped());
        $this->assertSame([], $answer->notices(), 'Nobody answered');
    }

    public function test_a_plan_model_is_named_by_its_usage_name(): void
    {
        $plan = $this->plan();
        $this->integration('openai');
        $answer = $this->start($plan, null, $this->pictures());
        $answer->retryAfter($this->refusal());

        $this->assertSame(['Model gpt-5.5 (ChatGPT plan) did not accept the pictures. Model openai-model (My openai) answered.'], $answer->notices());
    }

    public function test_the_stand_in_of_a_resting_plan_adds_no_notice_of_its_own(): void
    {
        $plan = $this->plan();
        $standIn = $this->integration('openai');
        $last = $this->integration('gemini');
        $answer = $this->start($plan, null, $this->pictures());

        $answer->follow($standIn, null);

        $this->assertPair($standIn, null, $answer);
        $this->assertSame([], $answer->notices());

        $this->assertTrue($answer->retryAfter($this->refusal()));
        $this->assertPair($last, null, $answer);
        $this->assertTrue($this->route->refuses($standIn, null));
        $this->assertFalse($this->route->refuses($plan, null), 'The plan rests, it did not refuse');
        // The plan never turned the pictures down, so it is not the one named
        $this->assertSame(['Model openai-model did not accept the pictures. Model gemini-model (My gemini) answered.'], $answer->notices());
    }

    public function test_without_pictures_the_stand_in_goes_on_for_a_resting_plan(): void
    {
        $plan = $this->plan();
        $standIn = $this->integration('openai');
        $answer = $this->start($plan, null, $this->pictures(answerable: true));

        $answer->follow($standIn, null);
        $this->assertTrue($answer->retryAfter($this->refusal()));

        $this->assertTrue($answer->picturesDropped());
        $this->assertPair($standIn, null, $answer);
    }

    public function test_nothing_reads_the_pictures_only_when_every_model_refused_them(): void
    {
        $chosen = $this->integration('openai');
        $this->integration('anthropic');
        $last = $this->integration('gemini');
        $answer = $this->start($chosen, null, $this->pictures());

        $answer->retryAfter($this->refusal());
        $this->assertTrue($answer->retryAfter(new ProviderError('Out of credits', 402)));
        $this->assertPair($last, null, $answer);
        $this->assertFalse($answer->retryAfter($this->refusal()));

        $this->assertFalse($answer->nothingReadsPictures(), 'One of them could not say');
    }

    public function test_an_error_of_the_stand_in_of_a_resting_plan_ends_the_walk(): void
    {
        $plan = $this->plan();
        $standIn = $this->integration('openai');
        $this->integration('gemini');
        $answer = $this->start($plan, null, $this->pictures(answerable: true));
        $answer->follow($standIn, null);

        $this->assertTrue($answer->retryAfter(new ProviderError('Down', 500)));
        $this->assertPair($standIn, null, $answer);
        $this->assertTrue($answer->picturesDropped(), 'It answers for the chosen one, so it gets the same second try');
        $this->assertFalse($answer->retryAfter(new ProviderError('Down', 500)));
        $this->assertPair($standIn, null, $answer);
        $this->assertSame(['Model openai-model did not accept the pictures, so this answer comes from the text alone.'], $answer->notices());
    }

    public function test_an_answer_with_pictures_forgets_the_refusal(): void
    {
        $chosen = $this->integration('openai');
        $this->route->remember($chosen, null);
        $this->route->remember($chosen, 'gpt-x');

        // The one try of a model that is known to refuse, see above
        $answer = $this->start($chosen, null, $this->pictures());
        $answer->answered();

        $this->assertFalse($this->route->refuses($chosen, 'openai-model'));
        $this->assertTrue($this->route->refuses($chosen, 'gpt-x'), 'Another model');

        $this->start($chosen, 'gpt-x', $this->pictures(answerable: true))->answered();
        $this->assertFalse($this->route->refuses($chosen, 'openai-model'));

        $this->route->remember($chosen, null);
        $answer = $this->start($chosen, 'gpt-x', $this->pictures(answerable: true));
        $this->assertTrue($answer->picturesDropped());
        $answer->answered();
        $this->assertTrue($this->route->refuses($chosen, 'gpt-x'), 'Text alone proves nothing');

        $this->route->forget($chosen, 'gpt-x');
        $this->assertFalse($this->route->refuses($chosen, 'gpt-x'));
    }

    public function test_openrouter_and_ollama_are_candidates_only_with_gold(): void
    {
        $chosen = $this->integration('openai');
        $this->integration('openrouter');
        $this->integration('ollama');
        $providers = fn () => array_map(fn ($pair) => $pair[0]->provider, $this->route->candidates($chosen, null, $this->settings));

        $this->assertSame(['openai'], $providers());

        $this->activateGold();

        $this->assertSame(['openai', 'openrouter', 'ollama'], $providers());
    }

    public function test_the_sentences_exist_in_every_language(): void
    {
        foreach (['switched', 'no_pictures', 'chosen_without_pictures', 'pages_cut', 'pages_unseen', 'text_cut', 'pictures_left_out', 'file_missing'] as $notice) {
            $keys[] = 'brain.attachments.notice_'.$notice;
        }

        foreach ([...$keys, 'brain.attachments.no_model_reads_pictures'] as $key) {
            $sentences = array_map(fn ($locale) => __($key, [], $locale), ['en', 'pl', 'de', 'es']);

            $this->assertCount(4, array_unique($sentences), $key);
            $this->assertNotContains($key, $sentences);
        }
    }

    private function start(AiIntegration $chosen, ?string $model, ConversationFiles $files): PictureAnswer
    {
        return PictureAnswer::start($this->route, $chosen, $model, $this->settings, $files);
    }

    private function pictures(bool $answerable = false, array $notices = []): ConversationFiles
    {
        return new ConversationFiles([1 => '[Attached files]'], [self::PICTURE], $notices, $answerable);
    }

    private function integration(string $provider): AiIntegration
    {
        return AiIntegration::create([
            'provider' => $provider, 'name' => 'My '.$provider, 'api_key' => 'secret-key',
            'default_model' => $provider.'-model', 'is_active' => true,
        ]);
    }

    /** @return ArrayObject<int, array{message: string, context: array<string, mixed>}> filled as warnings are written */
    private function warnings(): ArrayObject
    {
        $lines = new ArrayObject;
        Log::listen(function ($line) use ($lines) {
            if ($line->level === 'warning') {
                $lines[] = ['message' => $line->message, 'context' => $line->context];
            }
        });

        return $lines;
    }

    private function refusal(): ProviderError
    {
        return new ProviderError('This model does not support images', 400);
    }

    private function assertPair(AiIntegration $integration, ?string $model, PictureAnswer $answer): void
    {
        $this->assertSame([$integration->id, $model], [$answer->integration()->id, $answer->model()]);
    }
}
