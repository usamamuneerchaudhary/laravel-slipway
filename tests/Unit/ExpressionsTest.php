<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Usamamuneerchaudhary\Slipway\Config\ConfigException;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;

/** `${{ }}` inside an inline command, on GitHub Actions. */
final class ExpressionsTest extends TestCase
{
    private function yaml(string $command, array $overrides = []): string
    {
        return Fixture::compile(Fixture::minimal(array_replace([
            'stages' => ['test' => ['shards' => 2, 'steps' => [['run' => $command, 'name' => 'Run']]]],
        ], $overrides)))->files['github']->contents;
    }

    private function error(string $command): string
    {
        try {
            $this->yaml($command);
        } catch (ConfigException $e) {
            return implode("\n", $e->errors);
        }

        $this->fail('expected the command to be rejected');
    }

    public function test_safe_values_move_into_env_and_are_read_as_variables(): void
    {
        $yaml = $this->yaml('vendor/bin/pest --shard=${{ matrix.shard }}/2 --log=${{ github.run_id }}');

        $this->assertStringContainsString("        env:\n          SLIPWAY_MATRIX_SHARD: \${{ matrix.shard }}\n          SLIPWAY_GITHUB_RUN_ID: \${{ github.run_id }}\n", $yaml);
        $this->assertStringContainsString('vendor/bin/pest --shard=${SLIPWAY_MATRIX_SHARD}/2 --log=${SLIPWAY_GITHUB_RUN_ID}', $yaml);
    }

    public function test_secrets_point_to_the_secrets_key(): void
    {
        $error = $this->error('deploy --token=${{ secrets.API_TOKEN }}');

        $this->assertStringContainsString('reads a secret through the expression "${{ secrets.API_TOKEN }}"', $error);
        $this->assertStringContainsString("Add 'API_TOKEN' to the step's \"secrets\" and read it as \$API_TOKEN.", $error);
    }

    public function test_values_a_pull_request_author_controls_stay_blocked(): void
    {
        foreach (['github.event.pull_request.title', 'github.head_ref'] as $expression) {
            $error = $this->error('echo ${{ ' . $expression . ' }}');

            $this->assertStringContainsString('script injection', $error);
            $this->assertStringContainsString("Put it in the stage \"env\"", $error);
        }
    }

    public function test_other_expressions_suggest_job_env_rather_than_secrets(): void
    {
        $error = $this->error('echo ${{ github.ref_name }}');

        $this->assertStringContainsString('Set it as a job variable in the stage "env"', $error);
        $this->assertStringContainsString('read $VALUE instead', $error);
        $this->assertStringNotContainsString('secret', $error);
    }

    public function test_other_providers_are_warned_that_they_do_not_evaluate_expressions(): void
    {
        $result = Fixture::compile(Fixture::minimal([
            'drivers' => ['github' => true, 'gitlab' => true],
            'stages' => ['test' => [['run' => 'echo ${{ github.sha }}', 'name' => 'Show']]],
        ]));

        $this->assertNotEmpty(array_filter($result->warnings, static fn (string $w): bool => str_contains($w, 'which only GitHub Actions evaluates. gitlab pass it')));
    }
}
