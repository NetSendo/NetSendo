<?php

namespace Tests\Feature;

use Symfony\Component\Finder\Finder;
use Tests\TestCase;
use ZipArchive;

/**
 * Shops get the plugin as the zip from the panel and learn of a new version from
 * config('netsendo.plugins'). Version 1.1.1 changed the source alone: the panel went on
 * offering 1.1.0.
 */
class WooCommercePluginPackageTest extends TestCase
{
    public function test_every_place_names_the_same_version(): void
    {
        $plugin = $this->read('netsendo-woocommerce/netsendo-woocommerce.php');
        $guide = $this->read('UPDATE_GUIDE.md');
        $readme = $this->read('netsendo-woocommerce/readme.txt');
        $version = config('netsendo.plugins.woocommerce.version');

        $this->assertStringContainsString("\n * Version: {$version}\n", $plugin);
        $this->assertStringContainsString("define('NETSENDO_WC_VERSION', '{$version}');", $plugin);
        $this->assertStringContainsString("\nStable tag: {$version}\n", $readme);
        $this->assertStringContainsString("\n= {$version} =\n", $readme);
        $this->assertStringContainsString("## Current Version: {$version}\n", $guide);
        $this->assertStringContainsString("\n| {$version} ", $guide);
    }

    public function test_the_zip_of_the_panel_holds_the_plugin_as_it_is_in_the_source(): void
    {
        $source = [];
        foreach (Finder::create()->files()->in($this->path('netsendo-woocommerce')) as $file) {
            $source['netsendo-woocommerce/' . $file->getRelativePathname()] = sha1($file->getContents());
        }

        $zip = new ZipArchive();
        $this->assertTrue($zip->open($this->path('netsendo-woocommerce.zip'), ZipArchive::RDONLY));
        $packed = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            if (!str_ends_with($name = $zip->getNameIndex($i), '/')) {
                $packed[$name] = sha1($zip->getFromIndex($i));
            }
        }

        $this->assertEqualsCanonicalizing(array_keys($source), array_keys($packed));
        $this->assertEquals($source, $packed, 'Rebuild the zip: docs/PLUGIN_RELEASE_WORKFLOW.md');
        $this->assertCount(1, glob($this->path('*.zip')), 'One package, so that nobody installs an old one');
    }

    private function read(string $file): string
    {
        return file_get_contents($this->path($file));
    }

    private function path(string $file): string
    {
        return public_path("plugins/woocommerce/{$file}");
    }
}
