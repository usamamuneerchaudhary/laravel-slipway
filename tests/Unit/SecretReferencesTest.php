<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Usamamuneerchaudhary\Slipway\Config\ConfigException;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;

/** Secrets that reach the pipeline through `env` or `raw` belong in the "secrets" list too. */
final class SecretReferencesTest extends TestCase
{
    /** @param array<string,mixed> $config */
    private function errors(array $config): string
    {
        try {
            Fixture::compile(Fixture::minimal($config));
        } catch (ConfigException $e) {
            return implode("\n", $e->errors);
        }

        return '';
    }

    public function test_a_secret_read_in_an_env_map_must_be_declared(): void
    {
        $env = ['LICENSE' => '${{ secrets.NOVA_KEY }}'];

        foreach ([
            'pipeline' => ['env' => $env],
            'stage' => ['stages' => ['test' => ['env' => $env, 'steps' => ['pest']]]],
            'step' => ['stages' => ['test' => [['run' => 'true', 'env' => $env]]]],
        ] as $where => $config) {
            $this->assertStringContainsString('Secret [NOVA_KEY] is used by the pipeline but not declared', $this->errors($config), $where);
            $this->assertSame('', $this->errors($config + ['secrets' => ['NOVA_KEY']]), $where);
        }
    }

    public function test_a_secret_read_in_raw_must_be_declared(): void
    {
        $raw = ['jobs' => ['test' => ['steps+' => [['run' => 'true', 'env' => ['A' => "\${{ secrets['first'] || secrets.SECOND }}"]]]]]];
        $config = ['drivers' => ['github' => ['raw' => $raw]]];

        $errors = $this->errors($config);
        $this->assertStringContainsString('Secret [FIRST] is used by the pipeline but not declared', $errors);
        $this->assertStringContainsString('Secret [SECOND] is used by the pipeline but not declared', $errors);
        $this->assertSame([], Fixture::compile(Fixture::minimal($config + ['secrets' => ['FIRST', 'SECOND']]))->warnings);
    }

    public function test_raw_of_a_driver_that_is_off_is_not_read(): void
    {
        $this->assertSame('', $this->errors(['drivers' => [
            'gitlab' => true,
            'github' => ['enabled' => false, 'raw' => ['env' => ['A' => '${{ secrets.UNUSED }}']]],
        ]]));
    }

    public function test_the_token_github_creates_for_every_run_needs_no_declaration(): void
    {
        $this->assertSame('', $this->errors(['env' => ['TOKEN' => '${{ secrets.GITHUB_TOKEN }}']]));
    }

    public function test_reading_secrets_without_naming_them_is_rejected_in_env_and_reported_in_raw(): void
    {
        foreach (['toJSON(secrets)', 'secrets[github.ref_name]', "secrets[format('A_{0}', 1)]"] as $expression) {
            $value = '${{ ' . $expression . ' }}';

            $this->assertStringContainsString("env.ALL: \"{$value}\" reads secrets without naming them", $this->errors(['env' => ['ALL' => $value]]));

            $warnings = Fixture::compile(Fixture::minimal(['drivers' => ['github' => ['raw' => ['env' => ['ALL' => $value]]]]]))->warnings;
            $this->assertStringContainsString("drivers.github.raw: \"{$value}\" reads secrets without naming them", implode("\n", $warnings));
        }
    }

    public function test_other_names_that_contain_the_word_are_left_alone(): void
    {
        $this->assertSame('', $this->errors(['env' => ['A' => '${{ vars.secrets }}', 'B' => 'secrets.NAME', 'C' => '${{ env.my-secrets }}', 'D' => "\${{ github.ref_name == 'secrets' }}"]]));
    }
}
