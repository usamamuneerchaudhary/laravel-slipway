<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Usamamuneerchaudhary\Slipway\Config\ConfigException;
use Usamamuneerchaudhary\Slipway\Local\LocalPipelineScript;
use Usamamuneerchaudhary\Slipway\Steps\Pest;
use Usamamuneerchaudhary\Slipway\Steps\PhpUnit;
use Usamamuneerchaudhary\Slipway\Support\RequiredChecks;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;

final class ShardingTest extends TestCase
{
    private function config(array $overrides = []): array
    {
        return Fixture::minimal(array_replace([
            'drivers' => ['github' => true, 'gitlab' => true, 'bitbucket' => true, 'circleci' => true],
            'stages' => ['test' => ['pest' => ['parallel' => 4, 'shards' => 3, 'services' => ['mysql']]]],
        ], $overrides));
    }

    public function test_pest_runs_one_shard_per_job_with_a_fixed_number_of_processes(): void
    {
        $command = (string) (new Pest())->contribute(['parallel' => 4, 'shards' => 3])->steps[1]->run;

        $this->assertSame('vendor/bin/pest --parallel --processes=4 --shard="$SLIPWAY_SHARD/$SLIPWAY_SHARD_TOTAL"', $command);
        $this->assertSame(3, (new Pest())->contribute(['shards' => 3])->shards);
    }

    public function test_github_expands_shards_into_the_matrix_with_readable_names(): void
    {
        $yaml = Fixture::compile($this->config())->files['github']->contents;

        $this->assertStringContainsString("    name: Test (\${{ matrix.shard }}/3)\n", $yaml);
        $this->assertStringContainsString("      matrix:\n        shard:\n          - 1\n          - 2\n          - 3\n", $yaml);
        $this->assertStringContainsString("      SLIPWAY_SHARD: \${{ matrix.shard }}\n      SLIPWAY_SHARD_TOTAL: \"3\"\n", $yaml);
    }

    public function test_github_combines_shards_with_the_php_matrix(): void
    {
        $yaml = Fixture::compile($this->config([
            'drivers' => ['github' => true],
            'php' => ['8.3', '8.4'],
            'stages' => ['test' => ['matrix' => true, 'steps' => ['pest' => ['shards' => 2]]]],
        ]))->files['github']->contents;

        $this->assertStringContainsString('name: Test (PHP ${{ matrix.php }}, ${{ matrix.shard }}/2)', $yaml);
        $this->assertStringContainsString("        php:\n          - \"8.3\"\n          - \"8.4\"\n        shard:\n          - 1\n          - 2\n", $yaml);
    }

    public function test_required_checks_list_every_shard(): void
    {
        $pipeline = Fixture::compile($this->config([
            'drivers' => ['github' => true],
            'php' => ['8.3', '8.4'],
            'stages' => ['test' => ['matrix' => true, 'steps' => ['pest' => ['shards' => 2]]]],
        ]))->pipeline;

        $names = RequiredChecks::github($pipeline);

        $this->assertContains('Test (PHP 8.3, 1/2)', $names);
        $this->assertContains('Test (PHP 8.4, 2/2)', $names);
        $this->assertCount(5, $names);
    }

    public function test_gitlab_uses_a_parallel_matrix_for_shards(): void
    {
        $yaml = Fixture::compile($this->config())->files['gitlab']->contents;

        $this->assertStringContainsString("  parallel:\n    matrix:\n      - SLIPWAY_SHARD:\n          - \"1\"\n          - \"2\"\n          - \"3\"\n", $yaml);
        $this->assertStringContainsString("    SLIPWAY_SHARD_TOTAL: \"3\"\n", $yaml);
    }

    public function test_bitbucket_expands_each_shard_into_its_own_parallel_step(): void
    {
        $yaml = Fixture::compile($this->config())->files['bitbucket']->contents;

        foreach ([1, 2, 3] as $shard) {
            $this->assertStringContainsString("name: Test ({$shard}/3)", $yaml);
            $this->assertStringContainsString("export SLIPWAY_SHARD='{$shard}'\n", $yaml);
        }
        $this->assertStringContainsString("export SLIPWAY_SHARD_TOTAL='3'", $yaml);
    }

    public function test_circleci_uses_parallelism_and_numbers_shards_from_one(): void
    {
        $yaml = Fixture::compile($this->config())->files['circleci']->contents;

        $this->assertStringContainsString("    parallelism: 3\n", $yaml);
        $this->assertStringContainsString('export SLIPWAY_SHARD="$((CIRCLE_NODE_INDEX + 1))"', $yaml);
        $this->assertStringContainsString("      SLIPWAY_SHARD_TOTAL: \"3\"\n", $yaml);
    }

    public function test_a_stage_can_shard_its_own_commands(): void
    {
        $result = Fixture::compile(Fixture::minimal([
            'stages' => ['test' => ['shards' => 2, 'steps' => [['run' => 'php artisan test --shard="$SLIPWAY_SHARD/$SLIPWAY_SHARD_TOTAL"', 'name' => 'Tests']]]],
        ]));

        $this->assertStringContainsString('name: Test (${{ matrix.shard }}/2)', $result->files['github']->contents);
    }

    public function test_shards_set_twice_with_different_values_fail(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('shards is set to 2 on the stage and 3 on a step');

        Fixture::compile(Fixture::minimal(['stages' => ['test' => ['shards' => 2, 'steps' => ['pest' => ['shards' => 3]]]]]));
    }

    public function test_phpunit_and_minimum_coverage_cannot_be_sharded(): void
    {
        try {
            (new PhpUnit())->contribute(['shards' => 2]);
            $this->fail('expected PHPUnit to refuse shards');
        } catch (InvalidArgumentException $e) {
            $this->assertStringContainsString('option [shards] is not supported by PHPUnit', $e->getMessage());
        }

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('cannot enforce a minimum percentage together with [shards]');

        (new Pest())->contribute(['shards' => 2, 'coverage' => 80]);
    }

    public function test_a_local_run_covers_the_whole_suite_as_shard_one_of_one(): void
    {
        $pipeline = Fixture::compile($this->config(['drivers' => ['github' => true]]))->pipeline;

        $script = (new LocalPipelineScript())->generate($pipeline, 'github', ['options' => [], 'raw' => []]);

        $this->assertStringContainsString("export SLIPWAY_SHARD='1'\nexport SLIPWAY_SHARD_TOTAL='1'", $script);
    }
}
