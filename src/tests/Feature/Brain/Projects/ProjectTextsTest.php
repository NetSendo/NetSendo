<?php

namespace Tests\Feature\Brain\Projects;

use Illuminate\Support\Arr;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** What people read about projects: in four languages, on the licence page and in the guide. */
class ProjectTextsTest extends TestCase
{
    private const LOCALES = ['en', 'pl', 'de', 'es'];

    public function test_every_project_text_exists_in_four_languages(): void
    {
        $keys = fn (string $locale) => array_keys(Arr::dot($this->panelTexts($locale)['brain']['projects']));
        foreach (['pl', 'de', 'es'] as $locale) {
            $this->assertSame($keys('en'), $keys($locale), $locale);
            $this->assertSame(array_keys(Arr::dot(__('brain.projects', [], 'en'))), array_keys(Arr::dot(__('brain.projects', [], $locale))), $locale);
        }
    }

    public function test_projects_are_listed_as_a_silver_feature(): void
    {
        $this->assertContains('brain_projects', config('netsendo.plans.SILVER.sections.ai'));
        $this->assertSame('Projects in NetSendo Brain: each business with its own knowledge, lists and mailbox', data_get($this->panelTexts('en'), 'license.plan_features.brain_projects'));

        foreach (self::LOCALES as $locale) {
            $this->assertNotEmpty(data_get($this->panelTexts($locale), 'license.plan_features.brain_projects'), $locale);
        }
    }

    public function test_the_guide_has_every_text_of_the_projects_chapter_in_four_languages(): void
    {
        $component = file_get_contents(resource_path('js/Components/Brain/Projects/ProjectGuide.vue'));
        preg_match_all('/brain\.guide\.(projects_[a-z_0-9]+)/', $component, $used);
        $this->assertNotEmpty($used[1]);

        foreach (self::LOCALES as $locale) {
            foreach (array_unique($used[1]) as $key) {
                $this->assertNotEmpty(data_get($this->panelTexts($locale), "brain.guide.{$key}"), "{$locale}: {$key}");
            }
        }

        $this->assertStringContainsString('<ProjectGuide', file_get_contents(resource_path('js/Pages/Brain/Guide.vue')));
    }

    /** @return array<string, array{string, string, int, string}> */
    public static function pluralForms(): array
    {
        return [
            'en, one list of a project' => ['en', 'of_project', 1, 'Project GAPLI has 1 list with 12 subscribers and no campaigns in the last 7 days.'],
            'en, two lists of a project' => ['en', 'of_project', 2, 'Project GAPLI has 2 lists with 12 subscribers and no campaigns in the last 7 days.'],
            'en, one list outside' => ['en', 'general', 1, 'Outside the projects that Brain works on by itself, there is 1 list with 12 subscribers and no campaigns in the last 7 days.'],
            'en, two lists outside' => ['en', 'general', 2, 'Outside the projects that Brain works on by itself, there are 2 lists with 12 subscribers and no campaigns in the last 7 days.'],
            'pl, one list of a project' => ['pl', 'of_project', 1, 'Projekt GAPLI ma 1 listę i 12 subskrybentów, a w ostatnich 7 dniach nie było kampanii.'],
            'pl, two lists of a project' => ['pl', 'of_project', 2, 'Projekt GAPLI ma 2 listy i 12 subskrybentów, a w ostatnich 7 dniach nie było kampanii.'],
            'pl, five lists of a project' => ['pl', 'of_project', 5, 'Projekt GAPLI ma 5 list i 12 subskrybentów, a w ostatnich 7 dniach nie było kampanii.'],
            'pl, twenty two lists of a project' => ['pl', 'of_project', 22, 'Projekt GAPLI ma 22 listy i 12 subskrybentów, a w ostatnich 7 dniach nie było kampanii.'],
            'pl, one list outside' => ['pl', 'general', 1, 'Poza projektami, nad którymi Brain pracuje sam, jest 1 lista i 12 subskrybentów, a w ostatnich 7 dniach nie było kampanii.'],
            'pl, two lists outside' => ['pl', 'general', 2, 'Poza projektami, nad którymi Brain pracuje sam, są 2 listy i 12 subskrybentów, a w ostatnich 7 dniach nie było kampanii.'],
            'pl, five lists outside' => ['pl', 'general', 5, 'Poza projektami, nad którymi Brain pracuje sam, jest 5 list i 12 subskrybentów, a w ostatnich 7 dniach nie było kampanii.'],
            'de, one list of a project' => ['de', 'of_project', 1, 'Das Projekt GAPLI hat 1 Liste mit 12 Abonnenten und in den letzten 7 Tagen keine Kampagne.'],
            'de, one list outside' => ['de', 'general', 1, 'Außerhalb der Projekte, an denen Brain selbstständig arbeitet, gibt es 1 Liste mit 12 Abonnenten und in den letzten 7 Tagen keine Kampagne.'],
            'es, one list of a project' => ['es', 'of_project', 1, 'El proyecto GAPLI tiene 1 lista con 12 suscriptores y ninguna campaña en los últimos 7 días.'],
            'es, two lists outside' => ['es', 'general', 2, 'Fuera de los proyectos en los que Brain trabaja por su cuenta hay 2 listas con 12 suscriptores y ninguna campaña en los últimos 7 días.'],
        ];
    }

    #[DataProvider('pluralForms')]
    public function test_the_suggested_tasks_count_their_lists_in_words_that_fit(string $locale, string $key, int $lists, string $expected): void
    {
        app()->setLocale($locale);

        $this->assertSame($expected, trans_choice("brain.projects.suggested.{$key}", $lists, ['name' => 'GAPLI', 'lists' => $lists, 'count' => 12]));
    }

    private function panelTexts(string $locale): array
    {
        return json_decode(file_get_contents(resource_path("js/locales/{$locale}.json")), true, flags: JSON_THROW_ON_ERROR);
    }
}
