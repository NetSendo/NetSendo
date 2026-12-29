<?php

namespace Tests\Feature\Brain\Projects;

use App\Models\BrainProject;
use App\Models\User;
use App\Services\Brain\Projects\ProjectDirectory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Brain\Projects\Concerns\WorksWithProjects;
use Tests\TestCase;

/**
 * Which projects a user has, and which of them a text names.
 */
class ProjectDirectoryTest extends TestCase
{
    use RefreshDatabase;
    use WorksWithProjects;

    private User $user;

    private ProjectDirectory $directory;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = $this->brainUser();
        $this->directory = app(ProjectDirectory::class);
    }

    /** @return list<string> */
    private function named(string $text): array
    {
        return $this->directory->named($this->user->id, $text)->pluck('name')->all();
    }

    public function test_a_project_is_found_by_its_name_or_alias_as_whole_words(): void
    {
        $this->project('GAPLI', ['aliases' => ['gapli.com']]);
        $this->project('NetSendo');

        $this->assertSame(['GAPLI'], $this->named('napisz mail do klientów gapli'));
        $this->assertSame(['GAPLI'], $this->named('What sells on gapli.com?'));
        $this->assertSame([], $this->named('the gaplify campaign'));
        $this->assertSame(['GAPLI', 'NetSendo'], $this->named('compare GAPLI with NetSendo'));
    }

    public function test_the_longer_name_wins_and_short_aliases_never_match(): void
    {
        $this->project('GAPLI');
        $this->project('GAPLI Hurt', ['aliases' => ['ai']]);

        $this->assertSame(['GAPLI Hurt'], $this->named('offer for gapli hurt'));
        $this->assertSame(['GAPLI'], $this->named('a mail about GAPLI'));
        $this->assertSame([], $this->named('send the mail'));
        $this->assertSame([], $this->named('ai'));
    }

    public function test_a_name_covered_by_a_longer_one_still_counts_where_it_stands_alone(): void
    {
        $this->project('GAPLI');
        $this->project('GAPLI Hurt');

        $this->assertSame(['GAPLI', 'GAPLI Hurt'], $this->named('gapli hurt and also gapli'));
    }

    public function test_runs_of_whitespace_in_the_text_do_not_split_a_name(): void
    {
        $this->project('GAPLI');
        $this->project('GAPLI Hurt');

        foreach (['gapli  hurt', "gapli\thurt", "gapli\nhurt", "gapli \r\n hurt", "gapli\u{00A0}hurt"] as $text) {
            $this->assertSame(['GAPLI Hurt'], $this->named($text), json_encode($text));
        }
    }

    public function test_extra_spaces_in_a_stored_name_are_ignored(): void
    {
        $this->project('GAPLI  Hurt ', ['aliases' => [" Hurtownia \t GAPLI "]]);

        $this->assertSame(['GAPLI  Hurt '], $this->named('offer for gapli hurt'));
        $this->assertSame(['GAPLI  Hurt '], $this->named('hurtownia gapli'));
    }

    public function test_malformed_stored_aliases_are_skipped(): void
    {
        $scalar = $this->project('Scalar');
        $mixed = $this->project('Mixed');
        $none = $this->project('None');

        foreach ([[$scalar, '"abc"'], [$mixed, '[["x"], 5, null, "", "gapli.com"]'], [$none, 'null']] as [$project, $json]) {
            DB::table('brain_projects')->where('id', $project->id)->update(['aliases' => $json]);
        }
        $this->directory->forget();

        $this->assertSame(['Mixed'], $this->named('gapli.com'));
        $this->assertSame(['Mixed', 'None', 'Scalar'], $this->named('scalar, mixed and none'));
        $this->assertSame([], $this->named('abc'));
    }

    public function test_a_project_named_twice_appears_once(): void
    {
        $this->project('GAPLI', ['aliases' => ['gapli.com', 'Gapli']]);

        $this->assertSame(['GAPLI'], $this->named('GAPLI, gapli.com and gapli again'));
    }

    public function test_diacritics_and_case_are_ignored_on_both_sides(): void
    {
        $this->project('Księgarnia Łódź');
        $this->project('Sklep Zolw');

        $this->assertSame(['Księgarnia Łódź'], $this->named('raport dla KSIEGARNIA LODZ'));
        $this->assertSame(['Sklep Zolw'], $this->named('co w sklep żółw?'));
    }

    public function test_dots_and_dashes_in_a_name_are_taken_literally(): void
    {
        $this->project('Aderlo.Cloud', ['aliases' => ['e-imperium']]);

        $this->assertSame(['Aderlo.Cloud'], $this->named('hosting at aderlo.cloud.'));
        $this->assertSame(['Aderlo.Cloud'], $this->named('(e-imperium)'));
        $this->assertSame([], $this->named('aderlo cloud'));
        $this->assertSame([], $this->named('aderloxcloud'));
        $this->assertSame([], $this->named('aderlo.cloud2'));
    }

    public function test_the_order_is_by_sort_order_then_name(): void
    {
        $this->project('Beta', ['sort_order' => 1]);
        $this->project('Zeta');
        $this->project('Alfa', ['sort_order' => 1]);

        $this->assertSame(['Zeta', 'Alfa', 'Beta'], $this->directory->active($this->user->id)->pluck('name')->all());
        $this->assertSame(['Zeta', 'Alfa', 'Beta'], $this->named('beta, alfa and zeta'));
    }

    public function test_only_the_users_own_active_projects_are_found(): void
    {
        $mine = $this->project('GAPLI');
        $archived = $this->project('Old', ['archived_at' => now()]);
        $foreign = BrainProject::create(['user_id' => User::factory()->create()->id, 'name' => 'GAPLI']);

        $this->assertSame($mine->id, $this->directory->find($this->user->id, (string) $mine->id)?->id);
        $this->assertSame($mine->id, $this->directory->find($this->user->id, $mine->id)?->id);
        foreach ([$archived->id, $foreign->id, 'GAPLI', null, 0] as $id) {
            $this->assertNull($this->directory->find($this->user->id, $id));
        }
        $this->assertTrue($this->directory->hasAny($this->user->id));
        $this->assertFalse($this->directory->hasAny($foreign->user_id + 1000));
        $this->assertSame(['GAPLI'], $this->named('old gapli'));
    }

    public function test_anything_but_a_positive_whole_number_names_no_project(): void
    {
        $id = $this->project('GAPLI')->id;

        $odd = ['0', -$id, [$id], (float) $id, $id + 0.5, true, false, '', ' '.$id, $id.'abc', '+'.$id, $id.'.0', "{$id}\n", '1e3', new \stdClass];
        foreach ($odd as $value) {
            $this->assertNull($this->directory->find($this->user->id, $value), var_export($value, true));
        }
    }

    public function test_the_database_is_read_once_per_user(): void
    {
        $project = $this->project('GAPLI');

        DB::enableQueryLog();
        $this->directory->active($this->user->id);
        $this->directory->hasAny($this->user->id);
        $this->directory->find($this->user->id, $project->id);
        app(ProjectDirectory::class)->named($this->user->id, 'gapli');

        $this->assertCount(1, DB::getQueryLog());

        $this->directory->active($this->user->id + 1000);
        $this->directory->active($this->user->id + 1000);

        $this->assertCount(2, DB::getQueryLog());
    }

    public function test_the_cache_ends_with_the_request_or_job(): void
    {
        app()->forgetScopedInstances();

        $this->assertNotSame($this->directory, app(ProjectDirectory::class));
    }

    public function test_a_saved_or_deleted_project_is_seen_at_once(): void
    {
        $this->assertFalse($this->directory->hasAny($this->user->id));

        $project = BrainProject::create(['user_id' => $this->user->id, 'name' => 'GAPLI']);
        $this->assertSame(['GAPLI'], $this->named('gapli'));

        $project->update(['name' => 'NetSendo']);
        $this->assertSame([], $this->named('gapli'));
        $this->assertSame(['NetSendo'], $this->named('netsendo'));

        $project->update(['archived_at' => now()]);
        $this->assertNull($this->directory->find($this->user->id, $project->id));

        $project->update(['archived_at' => null]);
        $this->assertNotNull($this->directory->find($this->user->id, $project->id));

        $project->delete();
        $this->assertFalse($this->directory->hasAny($this->user->id));
    }

    public function test_forget_without_a_user_clears_every_user(): void
    {
        $project = $this->project('GAPLI');
        $this->directory->active($this->user->id);
        BrainProject::whereKey($project->id)->update(['name' => 'Renamed']);

        $this->assertSame(['GAPLI'], $this->directory->active($this->user->id)->pluck('name')->all());

        $this->directory->forget();

        $this->assertSame(['Renamed'], $this->directory->active($this->user->id)->pluck('name')->all());
    }
}
