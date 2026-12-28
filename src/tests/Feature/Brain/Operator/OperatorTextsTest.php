<?php

namespace Tests\Feature\Brain\Operator;

use App\Services\Brain\Operator\Enums\CallOutcome;
use App\Services\Brain\Operator\Enums\OperatorMode;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/** The texts of the screens on which the owner watches and steers Brain's use of the tools. */
class OperatorTextsTest extends TestCase
{
    private const LOCALES = ['en', 'pl', 'de', 'es'];

    private const COMPONENTS = 'js/Components/Brain/Operator';

    /** Pages that show these components or have texts of their own about them */
    private const PAGES = [
        'js/Pages/Brain/Index.vue',
        'js/Pages/Brain/Monitor.vue',
        'js/Pages/Brain/Tools/Index.vue',
        'js/Components/Brain/Tools/ToolReview.vue',
        'js/Components/Marketplace/ToolServerPage.vue',
    ];

    public function test_every_key_of_the_screens_exists_in_all_four_languages(): void
    {
        $keys = $this->usedKeys();
        $this->assertGreaterThan(80, count($keys), 'The search for keys finds too little');

        foreach (self::LOCALES as $locale) {
            $messages = $this->messages($locale);

            foreach ($keys as $key => $path) {
                $this->assertIsString(data_get($messages, $key), "{$path}: {$key} is missing in {$locale}.json");
            }
        }
    }

    public function test_the_languages_have_the_same_texts_with_the_same_parameters(): void
    {
        $sections = ['brain.operator', 'brain.tools', 'marketplace.tool_server'];

        foreach ($sections as $section) {
            $expected = $this->parameters('en', $section);
            $this->assertNotEmpty($expected);

            foreach (self::LOCALES as $locale) {
                $this->assertSame($expected, $this->parameters($locale, $section), "{$section} in {$locale}.json");
            }
        }
    }

    public function test_no_text_of_the_screens_is_left_unused(): void
    {
        $used = array_keys($this->usedKeys());

        foreach (array_keys($this->parameters('en', 'brain.operator')) as $key) {
            $this->assertContains("brain.operator.{$key}", $used);
        }
    }

    public function test_every_mode_and_outcome_of_the_server_has_a_name(): void
    {
        $messages = $this->messages('en');

        foreach (CallOutcome::cases() as $outcome) {
            $this->assertIsString(data_get($messages, "brain.operator.outcomes.{$outcome->value}"), $outcome->value);
        }
        foreach (OperatorMode::cases() as $mode) {
            $this->assertIsString(data_get($messages, "brain.operator.mode.{$mode->value}"), $mode->value);
        }
    }

    public function test_content_from_outside_is_never_put_in_as_markup(): void
    {
        foreach (File::allFiles(resource_path(self::COMPONENTS)) as $file) {
            $this->assertDoesNotMatchRegularExpression('/v-html|innerHTML/', $file->getContents(), $file->getFilename());
        }
    }

    /** @return array<string, string> complete keys => the file that uses them */
    private function usedKeys(): array
    {
        $paths = array_map(resource_path(...), self::PAGES);

        foreach (File::allFiles(resource_path(self::COMPONENTS)) as $file) {
            $paths[] = $file->getPathname();
        }

        $keys = [];

        foreach ($paths as $path) {
            preg_match_all('/\$?\bt\(\s*["\']((?:brain|marketplace|common)\.[a-z0-9_.]+)["\']\s*[,)]/', File::get($path), $matches);
            $keys += array_fill_keys($matches[1], basename($path));
        }

        return $keys;
    }

    /** @return array<string, list<string>> key => the parameters in its text, sorted */
    private function parameters(string $locale, string $section): array
    {
        $texts = array_map(function (string $text) {
            preg_match_all('/\{(\w+)\}/', $text, $matches);

            return collect($matches[1])->unique()->sort()->values()->all();
        }, Arr::dot(data_get($this->messages($locale), $section, [])));

        ksort($texts);

        return $texts;
    }

    private function messages(string $locale): array
    {
        return json_decode(File::get(resource_path("js/locales/{$locale}.json")), true);
    }
}
