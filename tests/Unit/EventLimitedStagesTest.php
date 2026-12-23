<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Usamamuneerchaudhary\Slipway\Config\ConfigException;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;
use Usamamuneerchaudhary\Slipway\Tests\Support\GitHubSimulator;

/** A stage limited with "on" must not switch off the stages and deploys that come after it. */
final class EventLimitedStagesTest extends TestCase
{
    private const array PULL_REQUEST = ['event_name' => 'pull_request', 'ref_name' => '7/merge'];

    private const array PUSH = ['event_name' => 'push'];

    private const array SCHEDULE = ['event_name' => 'schedule'];

    private function config(array $overrides = []): array
    {
        return Fixture::minimal(array_replace([
            'gate' => true,
            'triggers' => ['push' => ['main'], 'pull_request' => true, 'schedule' => ['0 3 * * 1']],
            'stages' => [
                'quality' => ['pint'],
                'audit' => ['on' => ['schedule'], 'steps' => ['composer-audit']],
                'test' => ['pest'],
            ],
            'environments' => ['production' => ['branch' => 'main', 'via' => 'forge']],
            'secrets' => ['FORGE_DEPLOY_URL'],
        ], $overrides));
    }

    private function github(array $overrides = []): string
    {
        return Fixture::compile($this->config($overrides))->files['github']->contents;
    }

    public function test_later_stages_run_on_github_when_a_limited_stage_is_skipped(): void
    {
        $yaml = $this->github();

        $onPullRequest = GitHubSimulator::run($yaml, self::PULL_REQUEST);
        $this->assertSame('skipped', $onPullRequest['audit']);
        $this->assertSame('success', $onPullRequest['test']);
        $this->assertSame('skipped', $onPullRequest['deploy-production']);

        $onPush = GitHubSimulator::run($yaml, self::PUSH);
        $this->assertSame('skipped', $onPush['audit']);
        $this->assertSame('success', $onPush['test']);
        $this->assertSame('success', $onPush['deploy-production']);

        $onSchedule = GitHubSimulator::run($yaml, self::SCHEDULE);
        $this->assertSame('success', $onSchedule['audit']);
        $this->assertSame('success', $onSchedule['test']);
    }

    public function test_a_failure_before_the_limited_stage_still_stops_everything_after_it(): void
    {
        $yaml = $this->github();

        foreach (['failure', 'cancelled'] as $outcome) {
            $results = GitHubSimulator::run($yaml, self::PUSH, ['quality' => $outcome]);

            $this->assertSame('skipped', $results['test'], $outcome);
            $this->assertSame('skipped', $results['deploy-production'], $outcome);
        }
    }

    public function test_a_failure_in_the_limited_stage_stops_later_stages_when_it_does_run(): void
    {
        $results = GitHubSimulator::run($this->github(), self::SCHEDULE, ['audit' => 'failure']);

        $this->assertSame('skipped', $results['test']);
    }

    public function test_a_failure_after_the_limited_stage_stops_the_deploy(): void
    {
        $results = GitHubSimulator::run($this->github(), self::PUSH, ['test' => 'failure']);

        $this->assertSame('skipped', $results['deploy-production']);
    }

    public function test_a_deploy_does_not_wait_for_a_last_stage_that_never_runs_with_it(): void
    {
        $yaml = $this->github(['stages' => [
            'test' => ['pest'],
            'mutate' => ['on' => ['schedule'], 'steps' => ['infection']],
        ]]);

        $this->assertSame(['test', 'slipway-guard'], Yaml::parse($yaml)['jobs']['deploy-production']['needs']);
        $this->assertSame('success', GitHubSimulator::run($yaml, self::PUSH)['deploy-production']);
        $this->assertSame('skipped', GitHubSimulator::run($yaml, self::PUSH, ['test' => 'failure'])['deploy-production']);
    }

    public function test_several_limited_stages_in_a_row(): void
    {
        $yaml = $this->github(['stages' => [
            'quality' => ['pint'],
            'audit' => ['on' => ['schedule'], 'steps' => ['composer-audit']],
            'preview' => ['on' => ['pull_request'], 'steps' => [['run' => 'echo preview']]],
            'test' => ['pest'],
        ]]);

        $this->assertSame('success', GitHubSimulator::run($yaml, self::PULL_REQUEST)['test']);
        $this->assertSame('success', GitHubSimulator::run($yaml, self::PUSH)['deploy-production']);
        $this->assertSame('skipped', GitHubSimulator::run($yaml, self::PULL_REQUEST, ['quality' => 'failure'])['test']);
        $this->assertSame('skipped', GitHubSimulator::run($yaml, self::PULL_REQUEST, ['preview' => 'failure'])['test']);
        $this->assertSame('skipped', GitHubSimulator::run($yaml, self::PUSH, ['quality' => 'failure'])['deploy-production']);
    }

    public function test_an_environment_with_its_own_trigger_still_waits_for_ci_when_the_one_before_it_is_not_in_the_run(): void
    {
        $config = $this->config([
            'triggers' => ['push' => ['main'], 'tags' => ['v*'], 'pull_request' => true],
            'stages' => ['test' => ['pest']],
            'environments' => [
                'staging' => ['branch' => 'main', 'via' => 'forge'],
                'production' => ['tag' => 'v*', 'after' => 'staging', 'via' => 'forge'],
            ],
        ]);
        $result = Fixture::compile($config);
        $yaml = $result->files['github']->contents;
        $tag = ['event_name' => 'push', 'ref_type' => 'tag', 'ref_name' => 'v1.0'];

        $this->assertSame('success', GitHubSimulator::run($yaml, $tag)['deploy-production']);
        $this->assertSame('skipped', GitHubSimulator::run($yaml, $tag)['deploy-staging']);
        $this->assertSame('skipped', GitHubSimulator::run($yaml, $tag, ['test' => 'failure'])['deploy-production']);
        $this->assertSame('skipped', GitHubSimulator::run($yaml, self::PUSH)['deploy-production']);
        $this->assertStringContainsString(
            'environments.production.after: [staging] does not deploy on every run of [production]',
            implode("\n", $result->warnings)
        );
    }

    public function test_a_stage_after_the_build_artifact_runs_on_pull_requests(): void
    {
        $yaml = $this->github(['stages' => [
            'test' => ['pest'],
            'build' => ['build-artifact'],
            'e2e' => [['run' => 'echo e2e']],
        ]]);

        $results = GitHubSimulator::run($yaml, self::PULL_REQUEST);
        $this->assertSame('skipped', $results['build']);
        $this->assertSame('success', $results['e2e']);
    }

    public function test_circleci_keeps_a_required_job_that_runs_on_every_event(): void
    {
        // CircleCI ignores a filtered-out requirement, but skips a job when all of them are filtered out.
        $yaml = Fixture::compile($this->config(['drivers' => ['circleci' => true]]))->files['circleci']->contents;

        $requires = [];
        foreach (Yaml::parse($yaml)['workflows']['ci']['jobs'] as $entry) {
            if (is_array($entry)) {
                $requires[(string) array_key_first($entry)] = reset($entry)['requires'] ?? [];
            }
        }

        $this->assertSame(['quality', 'slipway-guard', 'audit'], $requires['test']);
        $this->assertSame(['test'], $requires['deploy-production']);
    }

    public function test_circleci_rejects_a_job_that_would_only_follow_filtered_jobs(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('job [test] only follows [audit], which does not run on pull_request, push');

        Fixture::compile($this->config([
            'drivers' => ['circleci' => true],
            'guard' => false,
            'stages' => ['audit' => ['on' => ['schedule'], 'steps' => ['composer-audit']], 'test' => ['pest']],
        ]));
    }

    public function test_pipelines_without_a_limited_stage_keep_their_output(): void
    {
        $yaml = $this->github(['stages' => ['quality' => ['pint'], 'test' => ['pest']]]);

        $jobs = Yaml::parse($yaml)['jobs'];
        $this->assertSame(['quality', 'slipway-guard'], $jobs['test']['needs']);
        $this->assertArrayNotHasKey('if', $jobs['test']);
        $this->assertStringNotContainsString('needs.', str_replace('needs.*.result', '', $yaml));
    }
}
