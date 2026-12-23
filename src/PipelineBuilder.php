<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway;

use InvalidArgumentException;
use Throwable;
use Usamamuneerchaudhary\Slipway\Config\ConfigException;
use Usamamuneerchaudhary\Slipway\Config\Schema;
use Usamamuneerchaudhary\Slipway\Contracts\CachesResults;
use Usamamuneerchaudhary\Slipway\Contracts\Deployer;
use Usamamuneerchaudhary\Slipway\Contracts\PipelineStep;
use Usamamuneerchaudhary\Slipway\Deployers\DeployScript;
use Usamamuneerchaudhary\Slipway\Model\CacheDef;
use Usamamuneerchaudhary\Slipway\Model\Contribution;
use Usamamuneerchaudhary\Slipway\Model\Environment;
use Usamamuneerchaudhary\Slipway\Model\Job;
use Usamamuneerchaudhary\Slipway\Model\Pipeline;
use Usamamuneerchaudhary\Slipway\Model\Step;
use Usamamuneerchaudhary\Slipway\Model\TiaBaseline;
use Usamamuneerchaudhary\Slipway\Model\Triggers;
use Usamamuneerchaudhary\Slipway\Steps\BuildArtifact;
use Usamamuneerchaudhary\Slipway\Support\NotificationScript;
use Usamamuneerchaudhary\Slipway\Support\Registry;
use Usamamuneerchaudhary\Slipway\Support\SecretReferences;
use Usamamuneerchaudhary\Slipway\Support\ServiceCatalog;

/**
 * Turns a validated (normalized) config array into the provider-neutral Pipeline model.
 *
 * Stages run in order; jobs inside a stage run in parallel; every environment becomes
 * its own "deploy-<name>" stage after all CI stages.
 */
final class PipelineBuilder
{
    /** @var list<string> */
    private array $errors = [];

    /** @var list<array{php?:string,schedule?:string,coverage?:string,parallel?:bool}> */
    private array $tiaSpecs = [];

    /** @var list<string> */
    private array $warnings = [];

    private ?string $root = null;

    public function __construct(
        private readonly Registry $steps,
        private readonly Registry $deployers,
    ) {
    }

    /**
     * @param array<string,mixed> $config Output of Config\Schema::normalize().
     * @param string|null         $root   Project root, used to see which Bun lockfile exists.
     * @throws ConfigException
     */
    public function build(array $config, ?string $root = null): Pipeline
    {
        $this->errors = [];
        $this->warnings = [];
        $this->tiaSpecs = [];
        $this->root = $root;

        $triggers = new Triggers(
            pushBranches: $config['triggers']['push'],
            tags: $config['triggers']['tags'],
            pullRequest: $config['triggers']['pull_request'],
            pullRequestBranches: $config['triggers']['pull_request_branches'],
            schedule: $config['triggers']['schedule'],
            manual: $config['triggers']['manual'],
            pathsIgnore: $config['triggers']['paths_ignore'],
        );

        $enabled = $this->enabledEvents($triggers);
        if ($enabled === []) {
            $this->errors[] = 'triggers: nothing can start this pipeline. Enable push, pull_request, tags, schedule or manual.';
        }

        $jobs = [];
        $ciStages = [];

        $firstStage = true;
        foreach ($config['stages'] as $stageName => $stage) {
            $stageJobs = $this->buildStage((string) $stageName, $stage, $config, $enabled);

            if ($firstStage && $config['guard']) {
                // The drift guard runs alongside the first stage so it never adds wall-clock time.
                $stageJobs[] = $this->guardJob((string) $stageName, $config, $enabled);
            }
            $firstStage = false;

            $stageJobs = array_map(fn (Job $j): Job => $j->with(['needs' => $this->needsOf($j, $ciStages)]), $stageJobs);
            array_push($jobs, ...$stageJobs);
            $ciStages[] = $stageJobs;
        }

        if (isset($config['gate']) && $jobs !== []) {
            $jobs[] = $this->gateJob($config['gate'], $jobs, $config, $enabled);
        }

        $this->crossDriverWarnings($jobs, $config);

        $environments = [];
        $deployJobs = [];

        foreach ($config['environments'] as $name => $def) {
            $environment = new Environment(
                name: (string) $name,
                branch: $def['branch'],
                tag: $def['tag'],
                after: $def['after'],
                approval: $def['approval'],
                deployer: $def['via'],
                verify: $def['verify'],
                rollback: $def['rollback'],
                options: $def['options'],
            );
            $environments[$environment->name] = $environment;

            $job = $this->buildDeployJob($environment, $config, $ciStages, $deployJobs, $jobs);
            if ($job !== null) {
                $deployJobs[$environment->name] = $job;
                $jobs[] = $job;
            }
        }

        $jobs = $this->addNotifications($jobs, $config['notifications'], $config['name']);
        $tia = $this->tiaBaseline($config, $jobs);

        if ($this->errors !== []) {
            throw new ConfigException($this->errors);
        }

        return new Pipeline(
            name: $config['name'],
            triggers: $triggers,
            jobs: $jobs,
            environments: $environments,
            declaredSecrets: $config['secrets'],
            cancelSuperseded: $config['concurrency']['cancel_superseded'],
            notifications: $config['notifications'],
            tia: $tia,
            rawSecrets: $this->rawSecrets($config['drivers']),
        );
    }

    // ---------------------------------------------------------------------
    // CI stages
    // ---------------------------------------------------------------------

    /**
     * The earlier jobs a job waits for: those of the stage before it that can run together with it.
     * When a stage is limited with "on", it is not there in every run, so the job also waits for the
     * stage before that one, until each of its own runs has a job to follow.
     *
     * @param list<list<Job>> $stages The stages before this job, in order.
     * @return list<string>
     */
    private function needsOf(Job $job, array $stages): array
    {
        $needs = [];
        $open = $job->runs();

        foreach (array_reverse($stages) as $stage) {
            $together = array_values(array_filter($stage, static fn (Job $earlier): bool => $earlier->canRunWith($job)));
            $needs = [...array_map(static fn (Job $j): string => $j->id, $together), ...$needs];

            $open = array_filter($open, static function (array $run) use ($together): bool {
                foreach ($together as $earlier) {
                    if ($earlier->takesPartIn($run)) {
                        return false;
                    }
                }

                return true;
            });

            if ($open === []) {
                break;
            }
        }

        return $needs;
    }

    /**
     * @param array<string,mixed> $stage
     * @param array<string,mixed> $config
     * @param list<string>        $enabled
     * @return list<Job>
     */
    private function buildStage(string $name, array $stage, array $config, array $enabled): array
    {
        $units = [];
        foreach ($stage['steps'] as $entry) {
            $unit = $this->resolveEntry($name, $entry, $config);
            if ($unit !== null) {
                $units[] = $unit;
            }
        }

        if ($units === []) {
            return [];
        }

        $groups = $stage['options']['parallel']
            ? array_map(static fn (array $u): array => [$u], $units)
            : [$units];

        $jobs = [];
        $ids = [];
        foreach ($groups as $group) {
            $label = count($groups) > 1 ? $group[0]['label'] : null;
            $id = $label === null ? $name : $name . '-' . $this->slug($label);

            if (isset($ids[$id])) {
                $this->errors[] = "stages.{$name}: two parallel steps resolve to the same job id [{$id}]. Give inline steps distinct names.";
                continue;
            }
            $ids[$id] = true;

            $runner = $stage['options']['runner'] ?? [];
            $stepRunners = array_values(array_filter(array_map(static fn (array $u): array => $u['runner'], $group)));
            if ($stepRunners !== []) {
                $distinct = array_unique(array_map(static fn (array $r): string => (string) json_encode($r), $stepRunners));
                if (count($distinct) > 1 || count($stepRunners) < count($group)) {
                    $this->errors[] = "stages.{$name}: steps that share a job must use the same runner. Set \"parallel\" => true so each step gets its own job, or set \"runner\" on the stage.";
                }
                $runner = $stepRunners[0];
            }

            $cachePaths = [];
            foreach ($group as $unit) {
                array_push($cachePaths, ...$unit['cache']);
            }

            $jobs[] = $this->buildCiJob(
                $id,
                $name,
                $label,
                array_map(static fn (array $u): Contribution => $u['contribution'], $group),
                $stage['options'],
                $config,
                $enabled,
                $runner,
                $cachePaths,
            );
        }

        return $jobs;
    }

    /**
     * One job that needs every CI job and fails when any of them failed or was cancelled, so branch
     * protection can require a single, stable check name however jobs are renamed or split.
     *
     * @param list<Job>           $ciJobs
     * @param array<string,mixed> $config
     * @param list<string>        $enabled
     */
    private function gateJob(string $name, array $ciJobs, array $config, array $enabled): Job
    {
        return new Job(
            id: Schema::GATE_STAGE,
            name: $name,
            stage: Schema::GATE_STAGE,
            needs: array_map(static fn (Job $j): string => $j->id, $ciJobs),
            phpVersions: [],
            extensions: $config['extensions'],
            steps: [Step::run('All required jobs passed', 'echo "All required jobs passed."')],
            timeoutMinutes: min(10, $config['timeouts']['default']),
            events: $enabled,
            env: $config['env'],
            gate: true,
        );
    }

    /**
     * The drift guard: fails the build when a generated pipeline file was edited by hand
     * or config/slipway.php changed without re-running `php artisan slipway:compile`.
     *
     * @param array<string,mixed> $config
     * @param list<string>        $enabled
     */
    private function guardJob(string $stage, array $config, array $enabled): Job
    {
        return new Job(
            id: 'slipway-guard',
            name: 'Slipway: pipeline drift check',
            stage: $stage,
            needs: [],
            phpVersions: [end($config['php'])],
            extensions: $config['extensions'],
            caches: $config['cache'] ? [new CacheDef('composer', ['vendor/'], [$this->composerKeyFile($config)])] : [],
            steps: [
                Step::run('Install Composer dependencies', 'composer install --no-interaction --no-progress --prefer-dist'),
                Step::run('Check generated pipeline files are up to date', $config['artisan'] . ' slipway:check --no-interaction'),
            ],
            timeoutMinutes: $config['timeouts']['default'],
            events: $enabled,
            env: $config['env'],
        );
    }

    /**
     * @param array<string,mixed> $entry
     * @param array<string,mixed> $config
     * @return array{label:string,contribution:Contribution,runner:array<string,string|list<string>>,cache:list<string>}|null
     */
    private function resolveEntry(string $stage, array $entry, array $config): ?array
    {
        $runner = $entry['runner'] ?? [];
        $cache = $entry['cache'] ?? [];

        if ($entry['kind'] === 'inline') {
            $contribution = Contribution::steps(Step::run($entry['name'], $entry['run'], $entry['env'], $entry['secrets']));
            $services = $entry['services'] ?? [];
            if ($services !== []) {
                $contribution = $contribution
                    ->withServices(array_keys($services))
                    ->withServiceOptions(array_filter($services, static fn (array $o): bool => $o !== []));
            }

            return ['label' => $entry['name'], 'contribution' => $contribution, 'runner' => $runner, 'cache' => $cache];
        }

        $ref = $entry['ref'];
        $options = $entry['options'];
        $path = "stages.{$stage}.{$ref}";

        try {
            $step = $this->steps->resolve($ref);
        } catch (InvalidArgumentException $e) {
            $this->errors[] = "{$path}: " . $e->getMessage();

            return null;
        }

        if (! $step instanceof PipelineStep) {
            $this->errors[] = "{$path}: [{$ref}] does not implement " . PipelineStep::class . '.';

            return null;
        }

        if ($step instanceof BuildArtifact && ! array_key_exists('paths', $options)) {
            $options['paths'] = $config['artifact']['paths'];
        }

        if ($step instanceof CachesResults) {
            $step = $step->withResultCache($this->toolCaches($config));
        }

        try {
            $contribution = $step->contribute($options);
        } catch (InvalidArgumentException $e) {
            $this->errors[] = "{$path}: " . $e->getMessage();

            return null;
        } catch (Throwable $e) {
            $this->errors[] = "{$path}: step threw " . $e::class . ': ' . $e->getMessage();

            return null;
        }

        return ['label' => $this->labelFor($ref), 'contribution' => $contribution, 'runner' => $runner, 'cache' => $cache];
    }

    /**
     * @param list<Contribution>  $contributions
     * @param array<string,mixed> $options
     * @param array<string,mixed> $config
     * @param list<string>        $enabled
     * @param array<string,string|list<string>> $runner
     * @param list<string>        $cachePaths Extra cached paths set on the steps of this job.
     */
    private function buildCiJob(
        string $id,
        string $stage,
        ?string $label,
        array $contributions,
        array $options,
        array $config,
        array $enabled,
        array $runner = [],
        array $cachePaths = [],
    ): Job {
        $steps = [];
        $services = $options['services'];
        $serviceOptions = [];
        foreach ($options['service_options'] ?? [] as $service => $opts) {
            $serviceOptions[$service] = $opts;
        }
        $artifactPaths = [];
        $env = array_merge($config['env'], $options['env']);
        $needsNode = false;
        $needsBun = false;
        $coverage = null;
        $noDev = false;
        $shards = $options['shards'] ?? 1;
        $resultCaches = [];
        $fullHistory = false;

        foreach ($contributions as $c) {
            array_push($steps, ...$c->steps);
            $services = array_merge($services, $c->services);
            foreach ($c->serviceOptions as $service => $opts) {
                $serviceOptions[$service] = array_merge($serviceOptions[$service] ?? [], $opts);
            }
            $artifactPaths = array_merge($artifactPaths, $c->artifactPaths);
            $env = array_merge($env, $c->env);
            $needsNode = $needsNode || $c->requiresNode;
            $needsBun = $needsBun || $c->requiresBun;
            $coverage ??= $c->coverage;
            $noDev = $noDev || $c->noDev;
            $fullHistory = $fullHistory || $c->fullHistory;
            foreach ($c->caches as $cache) {
                $resultCaches[$cache->name] ??= $cache;
            }
            if ($c->shards > 1) {
                if ($shards > 1 && $shards !== $c->shards) {
                    $this->errors[] = "stages.{$stage}: shards is set to {$shards} on the stage and {$c->shards} on a step. Set it in one place.";
                }
                $shards = $c->shards;
            }
            if ($c->tia !== null) {
                $this->tiaSpecs[] = $c->tia;
            }
        }

        $steps = array_map(fn (Step $s): Step => $this->applyTokens($s, $config), $steps);

        foreach ($steps as $step) {
            if ($step->run === 'npx vite build') {
                $this->warn('build-assets preset "vite" runs `npx vite build` when script is omitted. Set script to a package.json script name to run that script with npm.');
            }
        }

        $services = array_values(array_unique($services));
        $artifactPaths = array_values(array_unique($artifactPaths));

        $node = null;
        if ($needsNode) {
            $node = $config['node'];
            if ($node === null) {
                $this->errors[] = "stages.{$stage}: a step needs Node.js but \"node\" is not set in config (e.g. 'node' => '22').";
            }
        }

        $bun = null;
        if ($needsBun) {
            $bun = $config['bun'];
            if ($bun === null) {
                $this->errors[] = "stages.{$stage}: a step needs Bun but \"bun\" is not set in config (e.g. 'bun' => '1.2.21').";
            }
        }

        $phpVersions = match (true) {
            $options['php'] === false => [],
            is_string($options['php']) => [$options['php']],
            $options['matrix'] => $config['php'],
            default => [end($config['php'])],
        };

        $serviceModels = [];
        foreach ($services as $service) {
            if (ServiceCatalog::has($service)) {
                $serviceModels[] = ServiceCatalog::configured(
                    $service,
                    array_merge($config['services'][$service] ?? [], $serviceOptions[$service] ?? [])
                );
            } else {
                $this->errors[] = "stages.{$stage}.services: unknown service [{$service}]; available: " . implode(', ', ServiceCatalog::names());
            }
        }

        if ($phpVersions !== []) {
            array_unshift($steps, Step::run(
                'Install Composer dependencies',
                'composer install --no-interaction --no-progress --prefer-dist' . ($noDev ? ' --no-dev --optimize-autoloader' : '')
            ));
        }

        $caches = [];
        if ($config['cache']) {
            if ($phpVersions !== []) {
                $caches[] = new CacheDef($noDev ? 'composer-nodev' : 'composer', ['vendor/'], [$this->composerKeyFile($config)]);
            }
            if ($node !== null) {
                $caches[] = new CacheDef('node', ['node_modules/'], ['package-lock.json']);
            }
            if ($bun !== null) {
                $caches[] = new CacheDef('bun', ['node_modules/'], [$this->bunKeyFile()]);
            }
        }

        if ($this->toolCaches($config)) {
            array_push($caches, ...array_values($resultCaches));
        }

        $paths = array_values(array_unique(array_merge($config['cache_paths'] ?? [], $options['cache'] ?? [], $cachePaths)));
        $names = array_map(static fn (CacheDef $c): string => $c->name, $caches);
        foreach ($paths as $path) {
            $name = 'path-' . $this->slug($path);
            while (in_array($name, $names, true)) {
                $name .= '-x';
            }
            $names[] = $name;
            $caches[] = CacheDef::results($name, [$path]);
        }

        $events = $options['on'] ?? ($artifactPaths !== [] ? array_values(array_intersect(['push', 'tag', 'manual'], $enabled)) : $enabled);
        foreach ($events as $event) {
            if (! in_array($event, $enabled, true)) {
                $this->errors[] = "stages.{$stage}.on: event [{$event}] is not enabled under \"triggers\".";
            }
        }

        $title = ucfirst(str_replace(['-', '_'], ' ', $stage));

        return new Job(
            id: $id,
            name: $label === null ? $title : "{$title}: {$label}",
            stage: $stage,
            phpVersions: $phpVersions,
            extensions: $options['extensions'] ?? $config['extensions'],
            coverage: $coverage,
            node: $node,
            bun: $bun,
            tools: [],
            services: $serviceModels,
            caches: $caches,
            steps: $steps,
            timeoutMinutes: $options['timeout'] ?? $config['timeouts']['default'],
            environment: null,
            manual: false,
            events: array_values($events),
            branches: null,
            tags: null,
            artifactPaths: $artifactPaths,
            consumesArtifact: false,
            env: $env,
            runner: $runner,
            shards: $shards,
            fullHistory: $fullHistory,
        );
    }

    // ---------------------------------------------------------------------
    // Deployment environments
    // ---------------------------------------------------------------------

    /**
     * @param array<string,mixed>  $config
     * @param list<list<Job>>      $ciStages     The CI stages, in order.
     * @param array<string,Job>    $deployJobs   Deploy jobs built so far, by environment name.
     * @param list<Job>            $jobs         All jobs so far (to check an artifact is published).
     */
    private function buildDeployJob(Environment $environment, array $config, array $ciStages, array $deployJobs, array $jobs): ?Job
    {
        $path = "environments.{$environment->name}";

        try {
            $deployer = $this->deployers->resolve($environment->deployer);
        } catch (InvalidArgumentException $e) {
            $this->errors[] = "{$path}.via: " . $e->getMessage();

            return null;
        }

        if (! $deployer instanceof Deployer) {
            $this->errors[] = "{$path}.via: [{$environment->deployer}] does not implement " . Deployer::class . '.';

            return null;
        }

        $problems = $deployer->validate($environment);
        foreach ($problems as $message) {
            $this->errors[] = "{$path}.options: {$message}";
        }

        if ($problems !== []) {
            // Never generate a script from options that failed validation.
            return null;
        }

        if ($environment->rollback && $environment->verify === null) {
            $this->errors[] = "{$path}.rollback: rollback is triggered by a failed verification, so \"verify\" must be configured too.";
        }

        if ($environment->rollback && ! $deployer->supportsRollback($environment)) {
            $this->errors[] = "{$path}.rollback: deployer [{$environment->deployer}] cannot roll back automatically with these options.";
        }

        $usesArtifact = $deployer->usesArtifact($environment);
        if ($usesArtifact) {
            $publishes = false;
            foreach ($jobs as $existing) {
                $publishes = $publishes || $existing->artifactPaths !== [];
            }
            if (! $publishes) {
                $this->errors[] = "{$path}: deployer [{$environment->deployer}] ships the build artifact, but no stage publishes one. Add 'build-artifact' to a stage.";
            }
        }

        // Which triggers start this environment, and which branch/tag filters apply.
        $parent = $environment->after !== null ? ($deployJobs[$environment->after] ?? null) : null;
        if ($environment->branch === null && $environment->tag === null && $parent !== null) {
            $events = $parent->events;
            $branches = $parent->branches;
            $tags = $parent->tags;
        } else {
            $events = [];
            $branches = null;
            $tags = null;
            if ($environment->branch !== null) {
                $events[] = 'push';
                $branches = [$environment->branch];
            }
            if ($environment->tag !== null) {
                $events[] = 'tag';
                $tags = [$environment->tag];
            }
        }

        $tools = $deployer->tools($environment);
        if ($environment->verify !== null) {
            $tools[] = 'curl';
        }
        $tools = array_values(array_unique($tools));

        $needsPhp = $deployer->needsPhp($environment);
        $steps = [];
        if ($usesArtifact) {
            $steps[] = Step::artifactDownload();
            $steps[] = Step::run('Unpack build artifact', BuildArtifact::unpackCommand());
        } elseif ($needsPhp) {
            $steps[] = Step::run('Install Composer dependencies', 'composer install --no-interaction --no-progress --prefer-dist');
        }

        $secrets = $deployer->requiredSecrets($environment);
        if ($environment->verify !== null && $environment->verify['url_secret'] !== null) {
            $secrets[] = $environment->verify['url_secret'];
        }

        $steps[] = Step::run(
            "Deploy to {$environment->name}",
            DeployScript::compose($environment, $deployer),
            [],
            $secrets,
        );

        $verifyMinutes = $environment->verify === null ? 0 : (int) ceil($environment->verify['retries'] * ($environment->verify['delay'] + 15) / 60);
        $timeout = min(360, max($config['timeouts']['default'], $verifyMinutes + 15));

        $job = new Job(
            id: 'deploy-' . $environment->name,
            name: 'Deploy: ' . $environment->name,
            stage: 'deploy-' . $environment->name,
            phpVersions: $needsPhp ? [end($config['php'])] : [],
            extensions: $config['extensions'],
            tools: $tools,
            caches: [],
            steps: $steps,
            timeoutMinutes: $timeout,
            environment: $environment->name,
            manual: $environment->approval,
            events: $events,
            branches: $branches,
            tags: $tags,
            consumesArtifact: $usesArtifact,
            env: $config['env'],
        );

        if ($parent !== null && $parent->runsWhenever($job)) {
            return $job->with(['needs' => [$parent->id]]);
        }

        // With its own branch or tag, this environment also deploys in runs the one before it is not
        // part of. It follows CI itself then, or a failed test run would not stop it.
        $needs = $this->needsOf($job, $ciStages);
        if ($parent !== null) {
            $this->warn("{$path}.after: [{$environment->after}] does not deploy on every run of [{$environment->name}], which has its own branch or tag. "
                . "[{$environment->name}] only waits for it in runs that contain both. Remove \"branch\" and \"tag\" to always deploy after it.");
            $parent->canRunWith($job) && $needs[] = $parent->id;
        }

        return $job->with(['needs' => $needs]);
    }

    // ---------------------------------------------------------------------
    // Notifications
    // ---------------------------------------------------------------------

    /**
     * @param list<Job>           $jobs
     * @param array<string,mixed> $notifications
     * @return list<Job>
     */
    private function addNotifications(array $jobs, array $notifications, string $pipelineName): array
    {
        if ($notifications === [] || $jobs === []) {
            return $jobs;
        }

        $lastStage = $jobs[count($jobs) - 1]->stage;
        $out = [];

        foreach ($jobs as $job) {
            $extra = [];
            $tools = $job->tools;

            foreach ($notifications as $channel => $cfg) {
                foreach ($cfg['on'] as $when) {
                    if ($when === 'success' && $job->stage !== $lastStage) {
                        continue;
                    }

                    $extra[] = Step::run(
                        ucfirst($channel) . ' notification (' . $when . ')',
                        NotificationScript::render($channel, $cfg['secret']),
                        ['SLIPWAY_JOB' => $job->name, 'SLIPWAY_PIPELINE' => $pipelineName, 'SLIPWAY_STATUS' => $when === 'success' ? 'succeeded' : 'FAILED'],
                        [$cfg['secret']],
                        $when === 'success' ? 'success' : 'failure',
                    );
                    $tools[] = 'curl';
                }
            }

            $out[] = $extra === [] ? $job : $job->with([
                'steps' => array_merge($job->steps, $extra),
                'tools' => array_values(array_unique($tools)),
            ]);
        }

        return $out;
    }

    // ---------------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------------

    /** @return list<string> */
    private function enabledEvents(Triggers $t): array
    {
        $events = [];
        $t->pullRequest && $events[] = 'pull_request';
        $t->hasPush() && $events[] = 'push';
        $t->hasTags() && $events[] = 'tag';
        $t->schedule !== [] && $events[] = 'schedule';
        $t->manual && $events[] = 'manual';

        return $events;
    }

    /**
     * Whether built-in steps keep their result caches (PHPStan, Pint, Pest). Follows `cache` unless
     * `cache.tools` says otherwise.
     *
     * @param array<string,mixed> $config
     */
    private function toolCaches(array $config): bool
    {
        return (bool) ($config['cache_tools'] ?? $config['cache']);
    }

    /**
     * Settings that only some providers can honour, reported once with the drivers they affect.
     *
     * @param list<Job>           $jobs
     * @param array<string,mixed> $config
     */
    private function crossDriverWarnings(array $jobs, array $config): void
    {
        $enabled = [];
        foreach ($config['drivers'] as $driver => $driverConfig) {
            if ($driverConfig['enabled']) {
                $enabled[] = (string) $driver;
            }
        }
        $others = array_values(array_diff($enabled, ['github']));

        foreach ($jobs as $job) {
            if ($job->runner !== []) {
                $missing = array_values(array_diff($enabled, array_keys($job->runner)));
                if ($missing !== []) {
                    $this->warn("stages.{$job->stage}: \"runner\" names no runner for " . implode(', ', $missing)
                        . ', so those jobs use the default runner. Give a map such as [\'github\' => \'ubuntu-latest-8-cores\', \'gitlab\' => [\'large\']] to size them too.');
                }
            }

            if ($others === []) {
                continue;
            }

            foreach ($job->services as $service) {
                if ($service->tmpfs) {
                    $this->warn("Service [{$service->name}] with tmpfs: only GitHub Actions and local runs can mount its data directory in memory. "
                        . implode(', ', $others) . ' start it without tmpfs.');
                }
            }

            foreach ($job->steps as $step) {
                if (is_string($step->run) && str_contains($step->run, '${{')) {
                    $this->warn("stages.{$job->stage}: step [{$step->name}] contains a \"\${{ }}\" expression, which only GitHub Actions evaluates. "
                        . implode(', ', $others) . ' pass it to the shell unchanged. Use $SLIPWAY_SHARD, $SLIPWAY_SHA or a stage env variable instead.');
                }
            }
        }
    }

    /**
     * @param  array<string,array<string,mixed>>  $drivers
     * @return list<string>
     */
    private function rawSecrets(array $drivers): array
    {
        $names = [];
        foreach ($drivers as $driver => $driverConfig) {
            if (! $driverConfig['enabled']) {
                continue;
            }

            array_push($names, ...SecretReferences::names($driverConfig['raw']));
            foreach (SecretReferences::unnamed($driverConfig['raw']) as $expression) {
                $this->warn("drivers.{$driver}.raw: \"\${{ {$expression} }}\" reads secrets without naming them, so Slipway cannot check them against the \"secrets\" list.");
            }
        }

        return array_values(array_unique($names));
    }

    /** @param array<string,mixed> $config */
    private function applyTokens(Step $step, array $config): Step
    {
        if ($step->run === null || (! str_contains($step->run, Step::ARTISAN) && ! str_contains($step->run, Step::LOCKED))) {
            return $step;
        }

        return new Step(
            $step->type,
            $step->name,
            str_replace([Step::ARTISAN, Step::LOCKED], [$config['artisan'], $config['lockfile'] ? ' --locked' : ''], $step->run),
            $step->env,
            $step->secrets,
            $step->runOn,
        );
    }

    /**
     * The file whose hash keys the Composer cache. Libraries do not commit composer.lock,
     * so their cache is keyed by composer.json instead (a missing file would break the cache key).
     *
     * @param array<string,mixed> $config
     */
    private function composerKeyFile(array $config): string
    {
        return $config['lockfile'] ? 'composer.lock' : 'composer.json';
    }

    /**
     * Bun projects commit bun.lock or bun.lockb, not both. CircleCI checksum fails when a
     * key file is missing, so the cache is keyed on the one file that exists.
     */
    private function bunKeyFile(): string
    {
        $root = $this->root;
        if ($root === null || $root === '') {
            return 'bun.lock';
        }

        $base = rtrim($root, '/\\');
        $text = is_file($base . '/bun.lock');
        $binary = is_file($base . '/bun.lockb');

        if ($text && $binary) {
            $this->warn('Both bun.lock and bun.lockb are present. The Bun cache is keyed on bun.lock so CircleCI does not checksum a second lockfile.');

            return 'bun.lock';
        }

        if ($binary) {
            return 'bun.lockb';
        }

        if (! $text) {
            $this->warn('No bun.lock or bun.lockb was found. The Bun cache is keyed on bun.lock. CircleCI fails the cache step when that file is missing.');
        }

        return 'bun.lock';
    }

    /** @return list<string> */
    public function warnings(): array
    {
        return $this->warnings;
    }

    private function warn(string $message): void
    {
        if (! in_array($message, $this->warnings, true)) {
            $this->warnings[] = $message;
        }
    }

    /**
     * @param array<string,mixed> $config
     * @param list<Job>           $jobs
     */
    private function tiaBaseline(array $config, array $jobs): ?TiaBaseline
    {
        if ($this->tiaSpecs === []) {
            return null;
        }

        $baselines = [];
        foreach ($this->tiaSpecs as $spec) {
            $baselines[] = $this->makeTia($spec, $config);
        }

        $fingerprints = array_unique(array_map(static fn (TiaBaseline $tia): string => $tia->fingerprint(), $baselines));
        if (count($fingerprints) > 1) {
            $this->errors[] = 'pest: option [tia] is set to different values on more than one step.';

            return null;
        }

        $baseline = $baselines[0];
        if ($baseline->parallel && ! $this->pestRunsInParallel($jobs)) {
            $this->warn('The Pest TIA baseline runs `vendor/bin/pest --parallel`. No Pest step in this pipeline does. Set parallel on the pest step, or set tia.parallel to false.');
        }

        return $baseline;
    }

    /** @param list<Job> $jobs */
    private function pestRunsInParallel(array $jobs): bool
    {
        foreach ($jobs as $job) {
            foreach ($job->steps as $step) {
                if (! is_string($step->run) || ! str_contains($step->run, 'vendor/bin/pest')) {
                    continue;
                }

                if (preg_match('/(^|\s)--parallel(\s|$)/', $step->run) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array{php?:string,schedule?:string,coverage?:string,parallel?:bool}  $spec
     * @param  array<string,mixed>  $config
     */
    private function makeTia(array $spec, array $config): TiaBaseline
    {
        /** @var list<string> $phpVersions */
        $phpVersions = $config['php'];
        $php = $spec['php'] ?? $phpVersions[array_key_last($phpVersions)];
        /** @var list<string> $push */
        $push = $config['triggers']['push'];

        return new TiaBaseline(
            php: $php,
            schedule: $spec['schedule'] ?? '0 3 * * *',
            coverage: $spec['coverage'] ?? 'xdebug',
            parallel: $spec['parallel'] ?? false,
            branch: $push[0] ?? 'main',
            lockfile: $config['lockfile'],
        );
    }

    private function slug(string $text): string
    {
        $slug = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower($text)), '-');

        return $slug === '' ? 'step' : $slug;
    }

    private function labelFor(string $ref): string
    {
        $short = str_contains($ref, '\\') ? substr($ref, (int) strrpos($ref, '\\') + 1) : $ref;

        return ucfirst(str_replace(['-', '_'], ' ', strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $short))));
    }
}
