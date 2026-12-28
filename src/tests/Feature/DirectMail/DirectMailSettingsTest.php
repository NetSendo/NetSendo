<?php

namespace Tests\Feature\DirectMail;

use Tests\TestCase;

/**
 * A Docker install changes these through its .env file only.
 */
class DirectMailSettingsTest extends TestCase
{
    private array $savedEnv = [];

    protected function tearDown(): void
    {
        foreach ($this->savedEnv as $name => $value) {
            $value === false ? putenv($name) : putenv("{$name}={$value}");
        }
        parent::tearDown();
    }

    private function settingsWith(array $env): array
    {
        foreach (['DIRECT_MAIL_REPLY_MATCH_DAYS', 'DIRECT_MAIL_RETENTION_MONTHS'] as $name) {
            $this->savedEnv[$name] ??= getenv($name);
            array_key_exists($name, $env) ? putenv("{$name}={$env[$name]}") : putenv($name);
        }

        return (require config_path('netsendo.php'))['direct_mail'];
    }

    public function test_the_reply_window_and_the_retention_come_from_the_environment(): void
    {
        $this->assertSame(['reply_match_days' => 30, 'retention_months' => 12], $this->settingsWith([]));
        $this->assertSame(
            ['reply_match_days' => 7, 'retention_months' => 0],
            $this->settingsWith(['DIRECT_MAIL_REPLY_MATCH_DAYS' => '7', 'DIRECT_MAIL_RETENTION_MONTHS' => '0']),
        );
    }

    public function test_the_env_example_names_both_settings(): void
    {
        $example = file_get_contents(base_path('../.env.example'));

        $this->assertStringContainsString('# DIRECT_MAIL_REPLY_MATCH_DAYS=30', $example);
        $this->assertStringContainsString('# DIRECT_MAIL_RETENTION_MONTHS=12', $example);
    }
}
