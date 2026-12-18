<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Usamamuneerchaudhary\Slipway\Config\ConfigException;
use Usamamuneerchaudhary\Slipway\Config\Schema;
use Usamamuneerchaudhary\Slipway\Model\Job;
use Usamamuneerchaudhary\Slipway\Steps\Larastan;
use Usamamuneerchaudhary\Slipway\Steps\Pint;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;

final class RunnersAndCachesTest extends TestCase
{
    private const array ALL = ['github' => true, 'gitlab' => true, 'bitbucket' => true, 'circleci' => true];

    /** @return array<string,Job> */
    private function jobs(array $config): array
    {
        $jobs = [];
        foreach (Fixture::compile($config)->pipeline->jobs as $job) {
            $jobs[$job->id] = $job;
        }

        return $jobs;
    }

    // ----------------------------------------------------------------- runners

    public function test_a_stage_runner_string_is_the_github_runs_on(): void
    {
        $yaml = Fixture::compile(Fixture::minimal([
            'stages' => ['quality' => ['pint'], 'test' => ['runner' => 'ubuntu-latest-8-cores', 'steps' => ['pest']]],
        ]))->files['github']->contents;

        $this->assertStringContainsString("  test:\n    name: Test\n    needs:\n      - quality\n      - slipway-guard\n    runs-on: ubuntu-latest-8-cores\n", $yaml);
        $this->assertStringContainsString("  quality:\n    name: Quality\n    runs-on: ubuntu-latest\n", $yaml);
    }

    public function test_a_runner_map_sizes_the_job_on_every_provider(): void
    {
        $files = Fixture::compile(Fixture::minimal([
            'drivers' => self::ALL,
            'stages' => ['test' => ['pest' => ['runner' => ['github' => 'big', 'gitlab' => ['saas-linux-large'], 'circleci' => 'large', 'bitbucket' => '4x']]]],
        ]))->files;

        $this->assertStringContainsString('runs-on: big', $files['github']->contents);
        $this->assertStringContainsString("  tags:\n    - saas-linux-large\n", $files['gitlab']->contents);
        $this->assertStringContainsString('resource_class: large', $files['circleci']->contents);
        $this->assertStringContainsString('size: 4x', $files['bitbucket']->contents);
    }

    public function test_a_step_runner_in_a_parallel_stage_sizes_only_that_job(): void
    {
        $jobs = $this->jobs(Fixture::minimal([
            'stages' => ['quality' => ['parallel' => true, 'steps' => ['pint', 'larastan' => ['runner' => 'big']]]],
        ]));

        $this->assertSame([], $jobs['quality-pint']->runner);
        $this->assertSame(['github' => 'big'], $jobs['quality-larastan']->runner);
    }

    public function test_steps_sharing_a_job_must_share_a_runner(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('steps that share a job must use the same runner');

        Fixture::compile(Fixture::minimal(['stages' => ['quality' => ['pint', 'larastan' => ['runner' => 'big']]]]));
    }

    public function test_a_runner_for_github_only_warns_about_the_other_providers(): void
    {
        $result = Fixture::compile(Fixture::minimal([
            'drivers' => ['github' => true, 'gitlab' => true],
            'stages' => ['test' => ['runner' => 'big', 'steps' => ['pest']]],
        ]));

        $this->assertNotEmpty(array_filter($result->warnings, static fn (string $w): bool => str_contains($w, '"runner" names no runner for gitlab')));
    }

    // ------------------------------------------------------------------ caches

    public function test_tool_results_are_cached_per_job_and_commit_by_default(): void
    {
        $yaml = Fixture::compile(Fixture::minimal(['stages' => ['quality' => ['pint', 'larastan']]]))->files['github']->contents;

        $this->assertStringContainsString("          path: .slipway-cache/pint/\n          key: pint-\${{ runner.os }}-php-8.3-quality-\${{ github.sha }}\n          restore-keys: pint-\${{ runner.os }}-php-8.3-quality-\n", $yaml);
        $this->assertStringContainsString('path: .slipway-cache/phpstan/', $yaml);
        $this->assertStringContainsString('vendor/bin/pint --test --cache-file=.slipway-cache/pint/pint.cache', $yaml);
        $this->assertStringContainsString('TMPDIR="$PWD/.slipway-cache/phpstan" vendor/bin/phpstan analyse', $yaml);
    }

    public function test_tool_caches_can_be_turned_off_on_their_own(): void
    {
        $jobs = $this->jobs(Fixture::minimal(['cache' => ['tools' => false], 'stages' => ['quality' => ['pint']]]));

        $this->assertSame(['composer'], array_map(static fn ($c): string => $c->name, $jobs['quality']->caches));
        $this->assertSame('vendor/bin/pint --test', $jobs['quality']->steps[1]->run);
    }

    public function test_cache_false_still_turns_every_cache_off(): void
    {
        $jobs = $this->jobs(Fixture::minimal(['cache' => false, 'stages' => ['quality' => ['pint', 'larastan']]]));

        $this->assertSame([], $jobs['quality']->caches);
        $this->assertStringNotContainsString('slipway-cache', implode("\n", array_map(static fn ($s): string => (string) $s->run, $jobs['quality']->steps)));
    }

    public function test_extra_paths_can_be_cached_for_every_job_a_stage_or_one_step(): void
    {
        $jobs = $this->jobs(Fixture::minimal([
            'cache' => ['paths' => ['.everywhere']],
            'stages' => [
                'quality' => ['parallel' => true, 'cache' => ['.stage'], 'steps' => ['pint', 'larastan' => ['cache' => ['.phpstan-cache']]]],
                'test' => ['pest'],
            ],
        ]));
        $paths = static fn (Job $job): array => array_merge(...array_map(static fn ($c): array => $c->isPerCommit() && str_starts_with($c->name, 'path-') ? $c->paths : [], $job->caches));

        $this->assertSame(['.everywhere', '.stage'], $paths($jobs['quality-pint']));
        $this->assertSame(['.everywhere', '.stage', '.phpstan-cache'], $paths($jobs['quality-larastan']));
        $this->assertSame(['.everywhere'], $paths($jobs['test']));
    }

    public function test_cache_paths_must_stay_inside_the_project(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('cache.paths.0: [/tmp/x] must be a relative path inside the project');

        Fixture::compile(Fixture::minimal(['cache' => ['paths' => ['/tmp/x']]]));
    }

    public function test_larastan_caches_the_tmp_dir_the_project_configures(): void
    {
        $contribution = (new Larastan())->withResultCache(true)->contribute(['tmp_dir' => 'build/phpstan']);

        $this->assertSame(['build/phpstan/'], $contribution->caches[0]->paths);
        $this->assertStringNotContainsString('TMPDIR', (string) $contribution->steps[0]->run);
    }

    public function test_result_caches_on_the_other_providers(): void
    {
        $files = Fixture::compile(Fixture::minimal(['drivers' => self::ALL, 'stages' => ['quality' => ['pint']]]))->files;

        $this->assertStringContainsString("    - key: pint-php8.3-quality\n      paths:\n        - .slipway-cache/pint/\n", $files['gitlab']->contents);
        $this->assertStringContainsString("    pint-php83-quality: .slipway-cache/pint\n", $files['bitbucket']->contents);
        $this->assertStringContainsString('- v1-pint-php8.3-quality-{{ .Revision }}', $files['circleci']->contents);
        $this->assertStringContainsString('- v1-pint-php8.3-quality-', $files['circleci']->contents);
    }

    public function test_new_settings_stay_out_of_the_config_hash_until_they_are_used(): void
    {
        $plain = (new Schema())->normalize(Fixture::minimal());
        $explicit = (new Schema())->normalize(Fixture::minimal(['cache' => ['dependencies' => true, 'tools' => true], 'gate' => false]));

        $this->assertSame($plain, $explicit);
        foreach (['gate', 'services', 'cache_tools', 'cache_paths'] as $key) {
            $this->assertArrayNotHasKey($key, $plain);
        }
        $this->assertSame(
            Fixture::compile(Fixture::minimal())->configHash,
            Fixture::compile(Fixture::minimal(['cache' => ['dependencies' => true]]))->configHash
        );
    }

    // --------------------------------------------------------------- diff only

    public function test_diff_only_fetches_full_history_and_passes_the_target_branch(): void
    {
        $files = Fixture::compile(Fixture::minimal([
            'drivers' => self::ALL,
            'stages' => ['quality' => ['pint' => ['diff_only' => true]]],
        ]));

        $github = $files->files['github']->contents;
        $this->assertStringContainsString("          persist-credentials: false\n          fetch-depth: 0\n", $github);
        $this->assertStringContainsString('SLIPWAY_BASE_REF: ${{ github.base_ref }}', $github);
        $this->assertStringContainsString('git diff --name-only --diff-filter=ACMR "origin/$SLIPWAY_BASE_REF...HEAD"', $github);

        $this->assertStringContainsString("    GIT_DEPTH: \"0\"\n    SLIPWAY_BASE_REF: \$CI_MERGE_REQUEST_TARGET_BRANCH_NAME\n", $files->files['gitlab']->contents);
        $this->assertStringContainsString("clone:\n                  depth: full\n", $files->files['bitbucket']->contents);
        $this->assertContains("CircleCI: diff_only steps check every file on CircleCI, which does not tell a job the pull request's target branch.", $files->warnings);
    }

    public function test_diff_only_runs_the_tool_on_changed_files_only_on_pull_requests(): void
    {
        $git = trim((string) shell_exec('command -v git 2>/dev/null'));
        if ($git === '') {
            $this->markTestSkipped('git is not installed.');
        }

        $dir = Fixture::tempDir();
        try {
            $run = static function (string $command) use ($dir): string {
                exec('(cd ' . escapeshellarg($dir) . ' && ' . $command . ') 2>&1', $out, $code);
                if ($code !== 0) {
                    throw new \RuntimeException(implode("\n", $out));
                }

                return implode("\n", $out);
            };

            $run('git init -q --bare origin.git && git clone -q origin.git work 2>/dev/null; cd work'
                . ' && git config user.email t@t && git config user.name t && git checkout -q -b main'
                . ' && echo "<?php" > a.php && echo "<?php" > b.php && echo x > notes.md && git add . && git commit -qm base && git push -q origin main 2>/dev/null'
                . ' && git checkout -q -b feature && echo "<?php // changed" > b.php && echo "<?php" > c.php && echo y > notes.md && git add . && git commit -qm change');

            $script = (string) (new Pint())->contribute(['diff_only' => true])->steps[0]->run;
            $script = str_replace('vendor/bin/pint --test', 'echo checked', $script);
            file_put_contents($dir . '/check.sh', $script);

            $onPullRequest = $run('cd work && SLIPWAY_BASE_REF=main sh ../check.sh');
            $this->assertStringContainsString('checked b.php c.php', $onPullRequest);

            $onPush = $run('cd work && sh ../check.sh');
            $this->assertSame('checked', $onPush);

            $run('cd work && git checkout -q main');
            $nothingChanged = $run('cd work && SLIPWAY_BASE_REF=main sh ../check.sh');
            $this->assertStringContainsString('No PHP files changed against main. Pint skipped.', $nothingChanged);
        } finally {
            Fixture::remove($dir);
        }
    }
}
