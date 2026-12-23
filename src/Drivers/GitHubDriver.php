<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Drivers;

use InvalidArgumentException;
use Usamamuneerchaudhary\Slipway\Model\CacheDef;
use Usamamuneerchaudhary\Slipway\Model\Feature;
use Usamamuneerchaudhary\Slipway\Model\Job;
use Usamamuneerchaudhary\Slipway\Model\Pipeline;
use Usamamuneerchaudhary\Slipway\Model\Service;
use Usamamuneerchaudhary\Slipway\Model\Step;
use Usamamuneerchaudhary\Slipway\Model\StepType;
use Usamamuneerchaudhary\Slipway\Model\Support;
use Usamamuneerchaudhary\Slipway\Support\Shell;
use Usamamuneerchaudhary\Slipway\Support\ShellQuoting;
use Usamamuneerchaudhary\Slipway\Support\Yaml;

/**
 * GitHub Actions.
 *
 * Driver options (config: drivers.github.options):
 *   runner       default "ubuntu-latest"
 *   permissions  workflow GITHUB_TOKEN permissions; default ['contents' => 'read'] (least privilege)
 *   pins         action name => ref (tag or full commit SHA) overriding the built-in defaults, e.g.
 *                ['actions/checkout' => '<40-char sha>']. Pinning to SHAs is recommended.
 *
 * A stage or step `runner` with a `github` entry replaces `runner` for that job.
 */
final class GitHubDriver extends AbstractDriver
{
    /**
     * Default major versions. Every actions/* default runs on Node.js 24: GitHub removed Node.js 20
     * from hosted runners, and these majors need Actions Runner 2.327.1 or later on self-hosted runners.
     * Pin to commit SHAs through the `pins` option for supply-chain safety.
     */
    private const ACTIONS = [
        'actions/checkout' => 'v7',
        'actions/cache' => 'v6',
        'actions/setup-node' => 'v7',
        'actions/upload-artifact' => 'v7',
        'actions/download-artifact' => 'v8',
        'shivammathur/setup-php' => 'v2',
    ];

    /**
     * Expressions that are safe to hand to a shell: values GitHub or the repository's admins set,
     * never the author of a pull request. They are moved into `env` and read as $SLIPWAY_<NAME>.
     */
    private const array SAFE_EXPRESSIONS = [
        '/^matrix\.[A-Za-z0-9_-]+$/D',
        '/^strategy\.(job-index|job-total)$/D',
        '/^github\.(sha|run_id|run_number|run_attempt|workflow|job|event_name|repository|repository_id|repository_owner|server_url|api_url|graphql_url|ref_type|retention_days)$/D',
        '/^runner\.(os|arch|temp|tool_cache)$/D',
        '/^vars\.[A-Za-z_][A-Za-z0-9_]*$/D',
    ];

    /** Expressions whose value the author of a pull request (or of an issue, comment, branch) controls. */
    private const array UNTRUSTED_EXPRESSIONS = [
        '/^github\.event(\.|$)/',
        '/^github\.head_ref$/D',
        '/^inputs\./',
        '/^github\.event_path$/D',
    ];

    /** @var array<string,string> */
    private array $pins = [];

    public function name(): string
    {
        return 'github';
    }

    public function label(): string
    {
        return 'GitHub Actions';
    }

    public function defaultPath(): string
    {
        return '.github/workflows/slipway.yml';
    }

    public function capabilities(): array
    {
        return [
            Feature::Matrix->value => Support::Full,
            Feature::Services->value => Support::Full,
            Feature::Approvals->value => Support::Partial,
            Feature::Environments->value => Support::Full,
            Feature::Concurrency->value => Support::Full,
            Feature::Schedule->value => Support::Full,
            Feature::ManualTrigger->value => Support::Full,
            Feature::Artifacts->value => Support::Full,
            Feature::PathFilters->value => Support::Full,
            Feature::Timeouts->value => Support::Full,
            Feature::Caching->value => Support::Full,
            Feature::ParallelJobs->value => Support::Full,
            Feature::TagTriggers->value => Support::Full,
        ];
    }

    public function notes(): array
    {
        return [
            Feature::Approvals->value => 'Rendered as a GitHub Environment. Required reviewers are repository settings that YAML cannot create or enforce: configure them under Settings > Environments.',
        ];
    }

    public function render(Pipeline $pipeline, array $options = []): string
    {
        $this->beginRender();
        $o = $this->loadPins($options);

        $runner = $this->stringOption($o, 'runner', 'ubuntu-latest');
        $permissions = $o['permissions'] ?? ['contents' => 'read'];
        if (! is_array($permissions)) {
            throw new InvalidArgumentException('github: option [permissions] must be an array such as [\'contents\' => \'read\'].');
        }

        $workflow = [
            'name' => $pipeline->name,
            'on' => $this->triggers($pipeline),
            'permissions' => $permissions,
        ];

        if ($pipeline->cancelSuperseded) {
            // Only pull-request runs are cancelled when superseded. A push that is mid-deploy
            // must be allowed to finish.
            $workflow['concurrency'] = [
                'group' => '${{ github.workflow }}-${{ github.ref }}',
                'cancel-in-progress' => "\${{ github.event_name == 'pull_request' }}",
            ];
        }

        $jobs = [];
        $errors = [];
        foreach ($pipeline->jobs as $job) {
            try {
                $jobs[$job->id] = $this->job($job, $pipeline, $runner);
            } catch (RenderException $e) {
                array_push($errors, ...$e->errors);
            }
        }
        if ($errors !== []) {
            throw new RenderException(array_values(array_unique($errors)));
        }
        $workflow['jobs'] = $jobs;

        $raw = $options['raw'] ?? [];
        $workflow = $this->mergeRaw($workflow, $raw);
        $this->lint($workflow, array_keys($jobs), is_array($raw) ? $raw : []);

        return Yaml::dump($workflow);
    }

    /**
     * The status-check name GitHub shows for one job (one matrix entry of it). Branch protection
     * requires checks by this name.
     */
    public static function checkName(Job $job, ?string $php = null, ?int $shard = null): string
    {
        return self::displayName($job, $php ?? '${{ matrix.php }}', $shard === null ? '${{ matrix.shard }}' : (string) $shard);
    }

    private static function displayName(Job $job, string $php, string $shard): string
    {
        $parts = [];
        $job->isMatrix() && $parts[] = 'PHP ' . $php;
        $job->isSharded() && $parts[] = $shard . '/' . $job->shards;

        return $parts === [] ? $job->name : $job->name . ' (' . implode(', ', $parts) . ')';
    }

    /**
     * Structural checks on the final workflow, after `raw` was merged: catches what GitHub would
     * only reject after the push (a job without runs-on or steps, needs on a job that does not exist).
     *
     * @param array<string,mixed> $workflow
     * @param list<string>        $generated
     * @param array<mixed>        $raw
     * @throws RenderException
     */
    private function lint(array $workflow, array $generated, array $raw): void
    {
        $errors = [];
        $jobs = $workflow['jobs'] ?? null;

        if (! is_array($jobs) || $jobs === [] || array_is_list($jobs)) {
            throw new RenderException(['jobs: the workflow has no jobs map after raw was merged.']);
        }

        $missing = static function (array $job): array {
            if (isset($job['uses'])) {
                return []; // a reusable workflow call has neither runs-on nor steps
            }

            $lacks = [];
            (! isset($job['runs-on']) || $job['runs-on'] === '' || $job['runs-on'] === []) && $lacks[] = 'runs-on';
            (! isset($job['steps']) || ! is_array($job['steps']) || $job['steps'] === []) && $lacks[] = 'steps';

            return $lacks;
        };

        $rawJobs = is_array($raw['jobs'] ?? null) ? $raw['jobs'] : [];
        $this->checkRawJobs($jobs, $rawJobs, $generated, 'raw.jobs', $missing, $errors);

        $ids = array_map('strval', array_keys($jobs));
        foreach ($jobs as $id => $job) {
            $at = in_array((string) $id, $generated, true) ? "jobs.{$id}" : "raw.jobs.{$id}";

            if (! is_array($job)) {
                $errors[] = "{$at}: must be a map.";
                continue;
            }

            if (in_array((string) $id, $generated, true)) {
                $lacks = $missing($job);
                if ($lacks !== []) {
                    $errors[] = "{$at}: has no " . implode(' or ', $lacks) . " after raw was merged. Check drivers.github.raw.jobs.{$id}.";
                }
            }

            foreach (is_array($job['steps'] ?? null) ? $job['steps'] : [] as $i => $step) {
                if (! is_array($step) || (! isset($step['run']) && ! isset($step['uses']))) {
                    $errors[] = "{$at}.steps.{$i}: a step needs \"run\" or \"uses\".";
                }
            }

            $needs = $job['needs'] ?? [];
            foreach (is_array($needs) ? $needs : [$needs] as $need) {
                if (! is_string($need) || ! in_array($need, $ids, true)) {
                    $errors[] = "{$at}.needs: [" . (is_scalar($need) ? $need : get_debug_type($need)) . '] is not a job in this workflow. Jobs: ' . implode(', ', $ids) . '.';
                } elseif ($need === (string) $id) {
                    $errors[] = "{$at}.needs: a job cannot need itself.";
                }
            }
        }

        if ($errors !== []) {
            throw new RenderException($errors);
        }
    }

    /**
     * Separate workflow for Pest TIA baseline recording. The pull-request suite stays a full run.
     *
     * @param  array<string,mixed>  $options
     */
    public function renderTiaBaseline(Pipeline $pipeline, array $options = []): string
    {
        $tia = $pipeline->tia;
        if ($tia === null) {
            throw new InvalidArgumentException('github: no Pest TIA baseline to render.');
        }

        $o = $this->loadPins($options);
        $runner = $this->stringOption($o, 'runner', 'ubuntu-latest');
        $permissions = $o['permissions'] ?? ['contents' => 'read'];
        if (! is_array($permissions)) {
            throw new InvalidArgumentException('github: option [permissions] must be an array such as [\'contents\' => \'read\'].');
        }

        $pest = 'vendor/bin/pest';
        $record = $pest . ($tia->parallel ? ' --parallel' : '') . ' --tia --coverage --fresh';
        $composer = 'composer install --no-interaction --no-progress --prefer-dist' . ($tia->lockfile ? ' --locked' : '');

        $workflow = [
            'name' => 'TIA Baseline',
            'on' => [
                'push' => ['branches' => [$tia->branch]],
                'schedule' => [['cron' => $tia->schedule]],
                'workflow_dispatch' => null,
            ],
            'permissions' => $permissions,
            'jobs' => [
                'baseline' => [
                    'name' => 'Pest TIA baseline',
                    'runs-on' => $runner,
                    'steps' => [
                        [
                            'name' => 'Check out code',
                            'uses' => $this->action('actions/checkout'),
                            'with' => [
                                'persist-credentials' => false,
                                'fetch-depth' => 0,
                            ],
                        ],
                        [
                            'name' => 'Set up PHP',
                            'uses' => $this->action('shivammathur/setup-php'),
                            'with' => [
                                'php-version' => $tia->php,
                                'coverage' => $tia->coverage,
                                'tools' => 'composer:v2',
                            ],
                        ],
                        [
                            'name' => 'Install Composer dependencies',
                            'run' => $composer . "\n",
                        ],
                        [
                            'name' => 'Record TIA baseline',
                            'run' => $record . "\n",
                        ],
                        [
                            'name' => 'Resolve TIA baseline path',
                            'id' => 'baseline',
                            'run' => 'echo "path=$(' . $pest . ' --baseline)" >> "$GITHUB_OUTPUT"' . "\n",
                        ],
                        [
                            'name' => 'Upload TIA baseline',
                            'uses' => $this->action('actions/upload-artifact'),
                            'with' => [
                                'name' => 'pest-tia-baseline',
                                'path' => '${{ steps.baseline.outputs.path }}',
                                'include-hidden-files' => true,
                                'retention-days' => 30,
                            ],
                        ],
                    ],
                ],
            ],
        ];

        return Yaml::dump($workflow);
    }

    // ---------------------------------------------------------------------

    /** @return array<string,mixed> */
    private function triggers(Pipeline $pipeline): array
    {
        $t = $pipeline->triggers;
        $on = [];

        if ($t->hasPush() || $t->hasTags()) {
            $push = [];
            $t->hasPush() && $push['branches'] = $t->pushBranches;
            $t->hasTags() && $push['tags'] = $t->tags;
            $t->pathsIgnore !== [] && $push['paths-ignore'] = $t->pathsIgnore;
            $on['push'] = $push;
        }

        if ($t->pullRequest) {
            $pr = [];
            $t->pullRequestBranches !== [] && $pr['branches'] = $t->pullRequestBranches;
            $t->pathsIgnore !== [] && $pr['paths-ignore'] = $t->pathsIgnore;
            $on['pull_request'] = $pr === [] ? null : $pr;
        }

        if ($t->schedule !== []) {
            $on['schedule'] = array_map(static fn (string $cron): array => ['cron' => $cron], $t->schedule);
        }

        if ($t->manual) {
            $on['workflow_dispatch'] = null;
        }

        return $on;
    }

    /** @return array<string,mixed> */
    private function job(Job $job, Pipeline $pipeline, string $runner): array
    {
        $out = ['name' => $this->jobName($job)];

        if ($job->needs !== []) {
            $out['needs'] = $job->needs;
        }

        $condition = $this->condition($job, $pipeline);
        if (! $job->gate) {
            $condition = $this->withSkippableNeeds($condition, $job, $pipeline);
        }

        if ($job->gate) {
            // always(): the gate must report a failure when a job it needs failed or was cancelled.
            // A skipped required check counts as passing, so the gate must never be skipped.
            $out['if'] = $condition === null ? 'always()' : "always() && ({$condition})";
        } elseif ($condition !== null) {
            $out['if'] = $condition;
        }

        $out['runs-on'] = $job->runner['github'] ?? $runner;
        $out['timeout-minutes'] = $job->timeoutMinutes;

        if ($job->environment !== null) {
            $out['environment'] = $job->environment;
            // Deploys for one environment queue instead of cancelling each other.
            $out['concurrency'] = ['group' => 'slipway-deploy-' . $job->environment, 'cancel-in-progress' => false];
        }

        if ($job->isMatrix() || $job->isSharded()) {
            $matrix = [];
            $job->isMatrix() && $matrix['php'] = $job->phpVersions;
            $job->isSharded() && $matrix['shard'] = $job->shardNumbers();
            $out['strategy'] = ['fail-fast' => false, 'matrix' => $matrix];
        }

        if ($job->services !== []) {
            $out['services'] = [];
            foreach ($job->services as $service) {
                $out['services'][$service->name] = $this->service($service);
            }
        }

        $env = $this->slipwayEnv();
        if ($job->isSharded()) {
            $env['SLIPWAY_SHARD'] = '${{ matrix.shard }}';
            $env['SLIPWAY_SHARD_TOTAL'] = (string) $job->shards;
        }
        if ($job->fullHistory) {
            $env['SLIPWAY_BASE_REF'] = '${{ github.base_ref }}';
        }
        $env = array_merge($env, $this->jobEnv($job, static fn (Service $s): string => '127.0.0.1'));
        $out['env'] = $env;

        $out['steps'] = $this->steps($job);

        return $out;
    }

    /**
     * GitHub skips a job when anything in its chain of needs was skipped, which includes a stage that
     * "on" keeps out of this run. Such a job checks its needs itself: each must have succeeded, or been
     * skipped in a run it does not take part in. Without a limited stage the default check is enough.
     */
    private function withSkippableNeeds(?string $condition, Job $job, Pipeline $pipeline): ?string
    {
        $limited = array_filter($pipeline->ancestors($job), static fn (Job $earlier): bool => ! $earlier->runsWhenever($job));
        if ($limited === []) {
            return $condition;
        }

        $parts = ['!cancelled()'];
        $condition !== null && $parts[] = "({$condition})";

        foreach ($job->needs as $id) {
            $earlier = $pipeline->job($id);
            $succeeded = "needs.{$id}.result == 'success'";
            $parts[] = $earlier->runsWhenever($job)
                ? $succeeded
                : "({$succeeded} || (needs.{$id}.result == 'skipped' && !(" . $this->condition($earlier, $pipeline) . ')))';
        }

        return implode(' && ', $parts);
    }

    private function jobName(Job $job): string
    {
        return self::displayName($job, '${{ matrix.php }}', '${{ matrix.shard }}');
    }

    /** @return array<string,string> */
    private function slipwayEnv(): array
    {
        return [
            'SLIPWAY_SHA' => '${{ github.sha }}',
            'SLIPWAY_REF' => '${{ github.ref_name }}',
            'SLIPWAY_REPO' => '${{ github.repository }}',
            'SLIPWAY_RUN_URL' => '${{ github.server_url }}/${{ github.repository }}/actions/runs/${{ github.run_id }}',
        ];
    }

    /** @return array<string,mixed> */
    private function service(Service $service): array
    {
        $def = ['image' => $service->image];

        if ($service->env !== []) {
            $def['env'] = $service->env;
        }

        if ($service->ports !== []) {
            $def['ports'] = array_map(static fn (int $p): string => "{$p}:{$p}", $service->ports);
        }

        $flags = [];
        if ($service->healthCmd !== null) {
            $flags[] = '--health-cmd="' . $service->healthCmd . '" --health-interval=10s --health-timeout=5s --health-retries=10';
        }
        if ($service->tmpfs && $service->dataDir !== null) {
            $flags[] = '--tmpfs ' . $service->dataDir;
        }
        $flags !== [] && $def['options'] = implode(' ', $flags);

        return $def;
    }

    /** @return list<array<string,mixed>> */
    private function steps(Job $job): array
    {
        $steps = [];
        $phpRef = $job->isMatrix() ? '${{ matrix.php }}' : ($job->phpVersions[0] ?? '');
        $needsCheckout = ! $job->consumesArtifact && ! $job->gate;

        if ($job->gate) {
            $steps[] = [
                'name' => 'Check the result of every job',
                'env' => ['SLIPWAY_RESULTS' => "\${{ join(needs.*.result, ' ') }}"],
                'run' => <<<'SH'
echo "Job results: $SLIPWAY_RESULTS"
for result in $SLIPWAY_RESULTS; do
  case "$result" in
    failure|cancelled)
      echo "At least one job failed or was cancelled." >&2
      exit 1
      ;;
  esac
done

SH,
            ];
        }

        $refCheck = $this->refCheck($job);
        if ($refCheck !== null) {
            $steps[] = ['name' => 'Check the exact branch or tag', 'run' => $refCheck];
        }

        if ($needsCheckout) {
            $with = ['persist-credentials' => false];
            // Diff-only steps compare against the pull request's target branch, which a shallow clone lacks.
            $job->fullHistory && $with['fetch-depth'] = 0;
            $steps[] = [
                'name' => 'Check out code',
                'uses' => $this->action('actions/checkout'),
                'with' => $with,
            ];
        }

        if ($job->needsPhp()) {
            $with = [
                'php-version' => $phpRef,
                'extensions' => implode(', ', $job->extensions),
                'coverage' => $job->coverage ?? 'none',
                'tools' => 'composer:v2',
            ];
            $steps[] = ['name' => 'Set up PHP', 'uses' => $this->action('shivammathur/setup-php'), 'with' => $with];
        }

        if ($job->node !== null) {
            $steps[] = [
                'name' => 'Set up Node.js',
                'uses' => $this->action('actions/setup-node'),
                // setup-node v5+ caches on its own when package.json names a package manager.
                // Slipway manages dependency caches itself (and `cache => false` must mean none).
                'with' => ['node-version' => $job->node, 'package-manager-cache' => false],
            ];
        }

        if ($job->bun !== null) {
            $steps[] = [
                'name' => 'Set up Bun',
                'run' => PhpBootstrap::githubBunInstall($job->bun),
            ];
        }

        foreach ($job->caches as $cache) {
            $phpPart = $this->cacheKeyedByPhp($cache->name) && $job->needsPhp() ? '-php-' . $phpRef : '';

            if ($cache->isPerCommit()) {
                // Saved for every commit, restored from the newest earlier save. The job id and shard
                // keep parallel jobs from racing for the same key.
                $shardPart = $job->isSharded() ? '-${{ matrix.shard }}' : '';
                $prefix = "{$cache->name}-\${{ runner.os }}{$phpPart}-{$job->id}{$shardPart}-";
                $steps[] = [
                    'name' => 'Cache ' . $this->cacheLabel($cache),
                    'uses' => $this->action('actions/cache'),
                    'with' => [
                        'path' => implode("\n", $cache->paths),
                        'key' => $prefix . '${{ github.sha }}',
                        'restore-keys' => $prefix,
                    ],
                ];
                continue;
            }

            $files = implode("', '", $cache->keyFiles);
            $prefix = "{$cache->name}-\${{ runner.os }}{$phpPart}-";
            $steps[] = [
                'name' => 'Cache ' . $cache->name . ' dependencies',
                'uses' => $this->action('actions/cache'),
                'with' => [
                    'path' => implode("\n", $cache->paths),
                    'key' => $prefix . "\${{ hashFiles('{$files}') }}",
                    'restore-keys' => $prefix,
                ],
            ];
        }

        foreach ($job->steps as $step) {
            $steps[] = $this->step($step, $job);
        }

        return $steps;
    }

    /** @return array<string,mixed> */
    private function step(Step $step, Job $job): array
    {
        if ($step->type === StepType::ArtifactUpload) {
            return [
                'name' => $step->name,
                'uses' => $this->action('actions/upload-artifact'),
                'with' => [
                    'name' => self::ARTIFACT_NAME,
                    'path' => implode("\n", array_map(fn (string $p): string => $this->globPath($p), $job->artifactPaths)),
                    'retention-days' => 7,
                    'if-no-files-found' => 'error',
                ],
            ];
        }

        if ($step->type === StepType::ArtifactDownload) {
            return [
                'name' => $step->name,
                'uses' => $this->action('actions/download-artifact'),
                'with' => ['name' => self::ARTIFACT_NAME, 'path' => '.'],
            ];
        }

        [$run, $expressionEnv] = $this->moveExpressions($step);

        $out = ['name' => $step->name];

        if ($step->runOn === 'failure') {
            $out['if'] = 'failure()';
        } elseif ($step->runOn === 'always') {
            $out['if'] = 'always()';
        }

        $env = array_merge($step->env, $expressionEnv);
        foreach ($step->secrets as $secret) {
            $env[$secret] = '${{ secrets.' . $secret . ' }}';
        }
        if ($env !== []) {
            $out['env'] = $env;
        }

        $out['run'] = rtrim($run, "\n") . "\n";

        return $out;
    }

    /**
     * GitHub pastes `${{ }}` values into the script before the shell runs it, so a value an attacker
     * controls becomes shell code. Safe values (matrix.*, github.sha, ...) are moved into `env` and read
     * as $SLIPWAY_<NAME>; secrets and untrusted values are rejected with what to do instead.
     *
     * @return array{0:string,1:array<string,string>} The command and the env it now needs.
     * @throws RenderException
     */
    private function moveExpressions(Step $step): array
    {
        $run = (string) $step->run;
        if (! str_contains($run, '${{')) {
            return [$run, []];
        }

        $env = [];
        $errors = [];
        $script = $run;
        $run = (string) preg_replace_callback('/\$\{\{\s*(.*?)\s*\}\}/s', function (array $match) use ($script, $step, &$env, &$errors): string {
            $m = array_column($match, 0);
            $expression = $m[1];

            if (preg_match('/^secrets\.([A-Za-z_][A-Za-z0-9_]*)$/D', $expression, $secret) === 1) {
                $errors[] = "Step [{$step->name}] reads a secret through the expression \"\${{ {$expression} }}\". Add '{$secret[1]}' to the step's \"secrets\" and read it as \${$secret[1]}.";

                return $m[0];
            }

            foreach (self::UNTRUSTED_EXPRESSIONS as $pattern) {
                if (preg_match($pattern, $expression) === 1) {
                    $errors[] = "Step [{$step->name}] uses the expression \"\${{ {$expression} }}\" in its command. Whoever opens a pull request can set that value, and GitHub would paste it into the script (script injection). "
                        . "Put it in the stage \"env\", e.g. 'env' => ['VALUE' => '\${{ {$expression} }}'], and read \"\$VALUE\" (quoted) in the command.";

                    return $m[0];
                }
            }

            foreach (self::SAFE_EXPRESSIONS as $pattern) {
                if (preg_match($pattern, $expression) === 1) {
                    $name = 'SLIPWAY_' . strtoupper(trim((string) preg_replace('/[^A-Za-z0-9]+/', '_', $expression), '_'));
                    $env[$name] = '${{ ' . $expression . ' }}';

                    // A variable does not expand in single quotes, so close them around it.
                    switch (ShellQuoting::at($script, $match[0][1])) {
                        case ShellQuoting::SINGLE_QUOTED:
                            return "'\"\${{$name}}\"'";
                        case ShellQuoting::ANSI_QUOTED:
                            return "'\"\${{$name}}\"$'";
                        case ShellQuoting::QUOTED_HEREDOC:
                            $errors[] = "Step [{$step->name}] uses the expression \"\${{ {$expression} }}\" in a heredoc with a quoted delimiter, where the shell expands nothing. "
                                . "Remove the quotes around the delimiter, or read the value outside the heredoc.";

                            return $m[0];
                        default:
                            return '${' . $name . '}';
                    }
                }
            }

            $errors[] = "Step [{$step->name}] uses the expression \"\${{ {$expression} }}\" in its command. Set it as a job variable in the stage \"env\" "
                . "(e.g. 'env' => ['VALUE' => '\${{ {$expression} }}']) and read \$VALUE instead. Only matrix.*, strategy.*, vars.* and fixed github.* values such as github.sha and github.run_id are moved there automatically.";

            return $m[0];
        }, $run, flags: PREG_OFFSET_CAPTURE);

        if ($errors !== []) {
            throw new RenderException($errors);
        }

        return [$run, $env];
    }

    private function cacheLabel(CacheDef $cache): string
    {
        return str_starts_with($cache->name, 'path-') ? implode(', ', $cache->paths) : $cache->name . ' results';
    }

    private function action(string $name): string
    {
        return $name . '@' . ($this->pins[$name] ?? self::ACTIONS[$name]);
    }

    /**
     * @param  array<string,mixed>  $options
     * @return array<string,mixed>
     */
    private function loadPins(array $options): array
    {
        $o = $options['options'] ?? [];
        if (! is_array($o)) {
            $o = [];
        }

        $this->assertOptions($o, ['runner', 'permissions', 'pins']);

        $this->pins = [];
        foreach ($o['pins'] ?? [] as $action => $ref) {
            if (! isset(self::ACTIONS[$action]) || ! is_string($ref) || preg_match('/^[A-Za-z0-9._\/-]+$/D', $ref) !== 1) {
                throw new InvalidArgumentException(sprintf(
                    'github: option [pins] must map one of (%s) to a tag or commit SHA.',
                    implode(', ', array_keys(self::ACTIONS))
                ));
            }
            $this->pins[$action] = $ref;
        }

        return $o;
    }

    /**
     * Job-level `if:` so a job only runs for the triggers it is meant for. Omitted when the
     * job runs for every enabled trigger.
     */
    private function condition(Job $job, Pipeline $pipeline): ?string
    {
        $enabled = [];
        $t = $pipeline->triggers;
        $t->pullRequest && $enabled[] = 'pull_request';
        $t->hasPush() && $enabled[] = 'push';
        $t->hasTags() && $enabled[] = 'tag';
        $t->schedule !== [] && $enabled[] = 'schedule';
        $t->manual && $enabled[] = 'manual';

        $jobEvents = $job->events;
        sort($jobEvents);
        sort($enabled);

        if ($jobEvents === $enabled && $job->branches === null && $job->tags === null) {
            return null;
        }

        $parts = [];
        foreach ($job->events as $event) {
            $parts[] = match ($event) {
                'pull_request' => "github.event_name == 'pull_request'",
                'push' => $this->pushCondition($job->branches),
                'tag' => $this->tagCondition($job->tags),
                'schedule' => "github.event_name == 'schedule'",
                'manual' => "github.event_name == 'workflow_dispatch'",
                default => throw new InvalidArgumentException("github: unknown event [{$event}]."),
            };
        }

        return implode(' || ', $parts);
    }

    /**
     * Expressions compare strings without looking at case, so the `if` of a deploy to "main" also passes
     * on a branch named "Main". The shell compares exactly, before the job reads any secret.
     */
    private function refCheck(Job $job): ?string
    {
        if ($job->environment === null || ($job->branches === null && $job->tags === null)) {
            return null;
        }

        $patterns = [];
        foreach (['push' => ['refs/heads/', $job->branches], 'tag' => ['refs/tags/', $job->tags]] as $event => [$prefix, $names]) {
            if (! in_array($event, $job->events, true)) {
                continue;
            }
            foreach ($names ?? ['*'] as $name) {
                $literal = rtrim($name, '*');
                $patterns[] = Shell::quote($prefix . $literal) . ($literal === $name ? '' : '*');
            }
        }

        return 'case "$GITHUB_REF" in' . "\n"
            . '  ' . implode('|', $patterns) . ") ;;\n"
            . "  *)\n"
            . '    echo "$GITHUB_REF is not a branch or tag that deploys to ' . $job->environment . '. Names are case-sensitive." >&2' . "\n"
            . "    exit 1\n"
            . "    ;;\n"
            . "esac\n";
    }

    /** @param list<string>|null $branches */
    private function pushCondition(?array $branches): string
    {
        $base = "github.event_name == 'push' && github.ref_type == 'branch'";
        if ($branches === null) {
            return "({$base})";
        }

        return "({$base} && (" . implode(' || ', array_map(fn (string $b): string => $this->nameMatch('github.ref_name', $b), $branches)) . '))';
    }

    /** @param list<string>|null $tags */
    private function tagCondition(?array $tags): string
    {
        $base = "github.ref_type == 'tag'";
        if ($tags === null) {
            return "({$base})";
        }

        return "({$base} && (" . implode(' || ', array_map(fn (string $b): string => $this->nameMatch('github.ref_name', $b), $tags)) . '))';
    }

    private function nameMatch(string $subject, string $pattern): string
    {
        if (str_contains($pattern, "'")) {
            throw new InvalidArgumentException("github: pattern [{$pattern}] cannot contain a single quote.");
        }

        if (preg_match('/^[^*?\[]*\*{1,2}$/D', $pattern) === 1) {
            return "startsWith({$subject}, '" . rtrim($pattern, '*') . "')";
        }

        if (preg_match('/[*?\[]/', $pattern) === 1) {
            throw new InvalidArgumentException(
                "github: pattern [{$pattern}] cannot be expressed as a job condition. Use an exact name or a trailing \"*\"."
            );
        }

        return "{$subject} == '{$pattern}'";
    }
}
