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
