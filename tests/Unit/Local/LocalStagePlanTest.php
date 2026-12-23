<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit\Local;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Usamamuneerchaudhary\Slipway\Local\LocalStagePlan;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;

final class LocalStagePlanTest extends TestCase
{
    public function test_it_runs_shell_steps_from_a_quality_stage(): void
    {
        $pipeline = Fixture::compile(Fixture::minimal([
            'stages' => ['quality' => ['pint']],
        ]))->pipeline;

        $plan = LocalStagePlan::for($pipeline, 'quality');

        $this->assertSame('quality', $plan->stage);
        $this->assertNotEmpty($plan->commands);
        $this->assertSame(['quality'], LocalStagePlan::runnableStages($pipeline));
        $this->assertStringContainsString('vendor/bin/pint', $plan->commands[count($plan->commands) - 1]['command']);
        $this->assertSame([], $plan->notes);
    }

    public function test_it_skips_jobs_with_services_and_deploys(): void
    {
        $pipeline = Fixture::compile(Fixture::full(['drivers' => ['github' => true]]))->pipeline;

        $test = LocalStagePlan::for($pipeline, 'test');
        $this->assertSame([], $test->commands);
        $this->assertNotEmpty(array_filter($test->skips, static fn (string $s): bool => str_contains($s, 'uses services')));

        $deploy = LocalStagePlan::for($pipeline, 'deploy-staging');
        $this->assertSame([], $deploy->commands);
        $this->assertNotEmpty(array_filter($deploy->skips, static fn (string $s): bool => str_contains($s, 'is a deploy')));
    }

    public function test_it_skips_secret_and_artifact_steps(): void
    {
        $pipeline = Fixture::compile(Fixture::full(['drivers' => ['github' => true]]))->pipeline;

        $quality = LocalStagePlan::for($pipeline, 'quality');
        $this->assertNotEmpty(array_filter($quality->skips, static fn (string $s): bool => str_contains($s, 'reads a secret')));

        $build = LocalStagePlan::for($pipeline, 'build');
        $this->assertNotEmpty(array_filter($build->skips, static fn (string $s): bool => str_contains($s, 'artifact steps')));
    }

    public function test_it_never_replaces_the_app_key_of_the_local_env_file(): void
    {
        $plan = LocalStagePlan::for(Fixture::compile(Fixture::minimal())->pipeline, 'test');

        $commands = implode("\n", array_column($plan->commands, 'command'));
        $this->assertStringContainsString('vendor/bin/pest', $commands);
        $this->assertStringNotContainsString('key:generate', $commands);
        $this->assertStringContainsString('replace the APP_KEY in your .env', implode("\n", $plan->skips));
    }

    public function test_it_never_removes_local_dev_dependencies(): void
    {
        $plan = LocalStagePlan::for(Fixture::compile(Fixture::minimal(['stages' => ['build' => ['build-artifact']]]))->pipeline, 'build');

        $this->assertSame([], $plan->commands);
        $this->assertStringContainsString('without dev dependencies', implode("\n", $plan->skips));
    }

    public function test_commands_get_the_environment_of_their_job_and_step(): void
    {
        $plan = LocalStagePlan::for(Fixture::compile(Fixture::minimal([
            'env' => ['DB_DATABASE' => 'app_testing', 'REMOTE' => '${{ github.actor }}'],
            'stages' => ['test' => ['env' => ['QUEUE_CONNECTION' => 'sync'], 'steps' => ['pest', ['run' => 'echo hi', 'env' => ['DB_DATABASE' => 'other']]]]],
        ]))->pipeline, 'test');

        $env = array_column($plan->commands, 'env', 'name');
        $this->assertSame(['DB_DATABASE' => 'app_testing', 'QUEUE_CONNECTION' => 'sync', 'APP_ENV' => 'testing'], $env['Run tests (Pest)']);
        $this->assertSame('other', $env['echo hi']['DB_DATABASE']);
    }

    public function test_it_skips_steps_with_expressions_only_github_can_evaluate(): void
    {
        $plan = LocalStagePlan::for(Fixture::compile(Fixture::minimal([
            'stages' => ['quality' => ['pint', ['name' => 'Show', 'run' => 'echo ${{ github.sha }}']]],
        ]))->pipeline, 'quality');

        $this->assertNotContains('Show', array_column($plan->commands, 'name'));
        $this->assertStringContainsString('Skipped step [Show] in [quality]: it uses a ${{ }} expression', implode("\n", $plan->skips));
    }

    public function test_a_matrix_job_runs_once_with_a_note(): void
    {
        $pipeline = Fixture::compile(Fixture::minimal([
            'php' => ['8.3', '8.4'],
            'stages' => ['test' => ['matrix' => true, 'steps' => ['pint']]],
        ]))->pipeline;

        $plan = LocalStagePlan::for($pipeline, 'test');

        $this->assertNotEmpty($plan->commands);
        $this->assertNotEmpty($plan->notes);
        $this->assertStringContainsString('PHP on PATH', $plan->notes[0]);
    }

    public function test_an_unknown_stage_is_rejected(): void
    {
        $pipeline = Fixture::compile(Fixture::minimal())->pipeline;

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown stage [quality]');

        LocalStagePlan::for($pipeline, 'quality');
    }
}
