<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Usamamuneerchaudhary\Slipway\Config\ConfigException;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;

final class RawOverridesTest extends TestCase
{
    /** @param array<string,mixed> $driver */
    private function compile(string $name, array $driver, array $overrides = []): \Usamamuneerchaudhary\Slipway\CompileResult
    {
        return Fixture::compile(Fixture::minimal(array_replace([
            'drivers' => [$name => $driver],
            'stages' => [
                'quality' => ['parallel' => true, 'steps' => ['pint', 'larastan']],
                'test' => ['pest' => ['services' => ['mysql']]],
            ],
        ], $overrides)));
    }

    private function errors(callable $compile): string
    {
        try {
            $compile();
        } catch (ConfigException $e) {
            return implode("\n", $e->errors);
        }

        $this->fail('expected the configuration to be rejected');
    }

    public function test_an_override_for_a_job_that_is_not_generated_fails_compilation(): void
    {
        $errors = $this->errors(fn () => $this->compile('github', ['raw' => ['jobs' => ['ci-quality' => ['services' => ['mysql' => ['image' => 'mysql:8.0']]]]]]));

        $this->assertStringContainsString('drivers.github: raw.jobs.ci-quality: Slipway generates no job [ci-quality]', $errors);
        $this->assertStringContainsString('without runs-on or steps', $errors);
        $this->assertStringContainsString('Generated jobs: quality-pint, quality-larastan, slipway-guard, test.', $errors);
        $this->assertStringContainsString('Did you mean one of [quality-pint, quality-larastan]?', $errors);
    }

    public function test_a_complete_extra_job_is_accepted_with_a_warning(): void
    {
        $result = $this->compile('github', ['raw' => ['jobs' => ['audit' => ['runs-on' => 'ubuntu-latest', 'steps' => [['run' => 'echo audit']]]]]]);

        $this->assertStringContainsString("  audit:\n    runs-on: ubuntu-latest\n", $result->files['github']->contents);
        $this->assertContains('GitHub Actions: raw.jobs.audit adds a job that Slipway does not generate.', $result->warnings);
    }

    public function test_needs_must_name_jobs_that_exist_after_the_merge(): void
    {
        $errors = $this->errors(fn () => $this->compile('github', ['raw' => ['jobs' => ['test' => ['needs' => ['quality']]]]]));

        $this->assertStringContainsString('jobs.test.needs: [quality] is not a job in this workflow.', $errors);
    }

    public function test_a_generated_job_cannot_lose_its_steps_or_runner(): void
    {
        $errors = $this->errors(fn () => $this->compile('github', ['raw' => ['jobs' => ['test' => ['runs-on' => null]]]]));

        $this->assertStringContainsString('jobs.test: has no runs-on after raw was merged.', $errors);
    }

    public function test_null_removes_a_generated_key(): void
    {
        $yaml = $this->compile('github', ['raw' => ['jobs' => ['test' => ['services' => null, 'timeout-minutes' => null]]]])->files['github']->contents;
        $test = substr($yaml, (int) strpos($yaml, "\n  test:\n"));

        $this->assertStringNotContainsString('services:', $test);
        $this->assertStringNotContainsString('timeout-minutes', $test);
    }

    public function test_null_still_adds_a_key_the_generated_yaml_lacks(): void
    {
        $yaml = $this->compile('github', ['raw' => ['on' => ['workflow_dispatch' => null]]])->files['github']->contents;

        $this->assertStringContainsString("  workflow_dispatch: null\n", $yaml);
    }

    public function test_list_markers_append_and_prepend_without_replacing_the_list(): void
    {
        $yaml = $this->compile('github', ['raw' => ['jobs' => ['test' => [
            'steps+' => [['name' => 'Upload report', 'run' => 'echo upload']],
            '+steps' => [['name' => 'Before checkout', 'run' => 'echo first']],
        ]]]])->files['github']->contents;
        $test = substr($yaml, (int) strpos($yaml, "\n  test:\n"));

        $this->assertMatchesRegularExpression('/steps:\n      - name: Before checkout\n.*\n      - name: Check out code/', $test);
        $this->assertStringContainsString("      - name: Run tests (Pest)\n        run: |\n          vendor/bin/pest --cache-directory=.slipway-cache/phpunit\n      - name: Upload report\n", $test);
        $this->assertStringNotContainsString('steps+', $yaml);
    }

    public function test_a_list_marker_on_something_that_is_not_a_list_is_rejected(): void
    {
        $errors = $this->errors(fn () => $this->compile('github', ['raw' => ['permissions+' => ['write']]]));

        $this->assertStringContainsString('raw.permissions+: [permissions] is not a list in the generated YAML', $errors);
    }

    public function test_gitlab_rejects_an_override_that_creates_a_job_without_a_script(): void
    {
        $errors = $this->errors(fn () => $this->compile('gitlab', ['raw' => ['ci-quality' => ['services' => ['mysql:8.0']]]]));

        $this->assertStringContainsString('drivers.gitlab: raw.ci-quality: Slipway generates no job [ci-quality], so this override creates a job without script.', $errors);
    }

    public function test_gitlab_still_accepts_top_level_keys_that_are_not_jobs(): void
    {
        $yaml = $this->compile('gitlab', ['raw' => ['default' => ['retry' => 1], '.template' => ['image' => 'php']]])->files['gitlab']->contents;

        $this->assertStringContainsString("default:\n  retry: 1\n", $yaml);
    }

    public function test_circleci_rejects_an_override_that_creates_a_job_without_an_executor(): void
    {
        $errors = $this->errors(fn () => $this->compile('circleci', ['raw' => ['jobs' => ['ci-quality' => ['environment' => ['A' => 'b']]]]]));

        $this->assertStringContainsString('drivers.circleci: raw.jobs.ci-quality: Slipway generates no job [ci-quality]', $errors);
    }

    public function test_bitbucket_rejects_a_step_without_a_script(): void
    {
        $errors = $this->errors(fn () => $this->compile('bitbucket', ['raw' => ['pipelines' => ['custom' => ['nightly' => [['step' => ['name' => 'Nightly']]]]]]]));

        $this->assertStringContainsString('pipelines.custom.nightly.0 (Nightly): a step needs a non-empty "script".', $errors);
    }

    public function test_policies_report_the_overrides_they_cannot_see(): void
    {
        $overrides = ['policies' => ['tests-before-deploy']];

        foreach ([
            'github' => [['jobs' => ['test' => ['if' => 'false', 'timeout-minutes' => 5]]], 'jobs.test.if'],
            'gitlab' => [['test' => ['allow_failure' => true, 'retry' => 1]], 'test.allow_failure'],
            'bitbucket' => [['pipelines' => ['custom' => ['nightly' => [['step' => ['name' => 'N', 'script' => ['true']]]]]]], 'pipelines.custom'],
            'circleci' => [['jobs' => ['test' => ['steps+' => ['checkout'], 'steps' => [['run' => 'true']], 'resource_class' => 'large']]], 'jobs.test.steps'],
        ] as $driver => [$raw, $path]) {
            $this->assertContains(
                "drivers.{$driver}.raw changes {$path}. Policies check the generated pipeline before raw is merged, so they do not see this.",
                $this->compile($driver, ['raw' => $raw], $overrides)->warnings,
            );
        }
    }

    public function test_a_removed_job_is_reported_as_well(): void
    {
        $result = $this->compile('github', ['raw' => ['jobs' => ['quality-pint' => null, 'test' => ['needs' => null]]]], ['policies' => ['tests-before-deploy']]);

        $this->assertStringContainsString('raw changes jobs.quality-pint, jobs.test.needs.', implode("\n", $result->warnings));
    }

    public function test_harmless_overrides_and_pipelines_without_policies_give_no_such_warning(): void
    {
        $harmless = ['raw' => ['permissions' => ['contents' => 'read'], 'jobs' => ['test' => ['steps+' => [['run' => 'true']], 'timeout-minutes' => 5]]]];
        $this->assertSame([], $this->compile('github', $harmless, ['policies' => ['tests-before-deploy']])->warnings);

        $this->assertSame([], $this->compile('github', ['raw' => ['jobs' => ['test' => ['if' => 'false']]]])->warnings);
    }
}
