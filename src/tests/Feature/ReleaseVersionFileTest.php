<?php

namespace Tests\Feature;

use Tests\TestCase;

/**
 * The VERSION file in the repository root names the release: the release
 * workflow reads it, tags `v<VERSION>` and publishes the GitHub release with
 * the section of CHANGELOG.md that carries the same number.
 *
 * On 2026-12-31 the file reached `main` empty. Nothing failed, and the
 * workflow published a release called "v".
 */
class ReleaseVersionFileTest extends TestCase
{
    public function test_version_file_holds_one_version_number(): void
    {
        $this->assertMatchesRegularExpression(
            '/\A\d+\.\d+\.\d+\n?\z/',
            $this->rootFile('VERSION'),
            'The VERSION file must hold one version number such as 2.19.0 and nothing else.'
        );
    }

    public function test_version_file_and_the_panel_name_the_same_version(): void
    {
        $this->assertSame(config('netsendo.version'), trim($this->rootFile('VERSION')));
    }

    public function test_changelog_has_the_section_the_release_is_made_from(): void
    {
        $version = trim($this->rootFile('VERSION'));

        // The header the release workflow reads its title from: "## [2.19.0] – Title - 2026-12-31".
        $this->assertMatchesRegularExpression(
            '/^## \[' . preg_quote($version, '/') . '\] – .+ - \d{4}-\d{2}-\d{2}$/m',
            $this->rootFile('CHANGELOG.md'),
            "CHANGELOG.md has no section for version \"{$version}\"."
        );
    }

    /**
     * A file of the repository root. A copy that holds `src` alone (the
     * development container mounts only that folder) has no such file.
     */
    private function rootFile(string $name): string
    {
        $path = base_path('../' . $name);

        if (! is_file($path)) {
            $this->markTestSkipped("{$name} is not part of this copy of the application.");
        }

        return (string) file_get_contents($path);
    }
}
