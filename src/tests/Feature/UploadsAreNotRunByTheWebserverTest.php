<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The second layer behind UploadFileNameTest: what lies in the public upload folder is never run,
 * whatever its name. nginx takes the first matching regular expression in the order of the file,
 * so the rule for uploads has to stand before the one that hands .php to the app.
 */
class UploadsAreNotRunByTheWebserverTest extends TestCase
{
    private string $nginx;

    protected function setUp(): void
    {
        parent::setUp();

        $this->nginx = file_get_contents(base_path('../docker/nginx/default.conf'));
    }

    #[DataProvider('uploads')]
    public function test_an_uploaded_script_is_not_found(string $uri): void
    {
        $this->assertStringContainsString('return 404;', $this->locationFor($uri) ?? 'no rule');
    }

    public static function uploads(): array
    {
        return [
            ['/storage/cardintel/1/file.php'],
            ['/storage/media/1/2026/02/file.PHP'],
            ['/storage/media/1/2026/02/file.php8'],
            ['/storage/media/1/2026/02/file.phtml'],
            ['/storage/templates/images/file.phar'],
            ['/storage/media/file.php/more'],
        ];
    }

    #[DataProvider('pictures')]
    public function test_other_uploads_and_the_panel_are_served_as_before(string $uri): void
    {
        $this->assertNull($this->locationFor($uri));
    }

    public static function pictures(): array
    {
        return [
            ['/storage/media/1/2026/02/logo.svg'],
            ['/storage/media/1/2026/02/php.png'],
            ['/storage/media/1/2026/02/card.php.jpg'],
            ['/storage/cardintel/1/card.heic'],
            ['/dashboard'],
        ];
    }

    public function test_the_panel_itself_still_runs(): void
    {
        $this->assertStringContainsString('fastcgi_pass app:9000;', $this->locationFor('/index.php') ?? 'no rule');
    }

    public function test_no_upload_but_a_pdf_is_served_without_the_policy_that_stops_scripts(): void
    {
        $this->assertSame(1, preg_match('/map \$uri \$upload_csp \{\s*default "([^"]*sandbox)";\s*"~\*(\S+)" "";\s*\}/', $this->nginx, $map), 'no policy for uploads');
        [, $policy, $exempt] = $map;

        $this->assertStringContainsString("default-src 'none'", $policy);
        $this->assertStringNotContainsString('allow-scripts', $policy);
        // By name: nginx chooses the type it sends from the name as well
        foreach (['logo.svg', 'page.html', 'page.shtml', 'page.xml', 'photo.jpg', 'pdf', 'offer.pdf.svg'] as $file) {
            $this->assertDoesNotMatchRegularExpression("~{$exempt}~i", "/storage/media/{$file}");
        }
        // The PDF viewer of a browser does not work under it
        $this->assertMatchesRegularExpression("~{$exempt}~i", '/storage/media/offer.PDF');
        $this->assertMatchesRegularExpression('/location \/storage \{[^}]*add_header Content-Security-Policy \$upload_csp;/', $this->nginx);
    }

    /** The body of the regular expression location nginx would choose, null when none matches. */
    private function locationFor(string $uri): ?string
    {
        preg_match_all('/^\s*location (~\*?) (\S+) \{([^}]*)\}/m', $this->nginx, $locations, PREG_SET_ORDER);

        foreach ($locations as [, $operator, $expression, $body]) {
            if (preg_match("\x01{$expression}\x01".($operator === '~*' ? 'i' : ''), $uri) === 1) {
                return $body;
            }
        }

        return null;
    }
}
