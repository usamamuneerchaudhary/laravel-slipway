<?php

/*
|--------------------------------------------------------------------------
| Slipway: CI/CD defined once, compiled for every provider
|--------------------------------------------------------------------------
|
| This file is the single source of truth for your pipeline. The YAML files
| (.github/workflows/slipway.yml, bitbucket-pipelines.yml, .gitlab-ci.yml, .circleci/config.yml) are
| GENERATED from it and committed. Never edit them by hand.
|
|   php artisan slipway:compile         write the YAML files
|   php artisan slipway:check           fail if the YAML is out of date (runs in CI too)
|   php artisan slipway:explain         describe the pipeline in plain English
|   php artisan slipway:drivers         which features each provider supports
|   php artisan slipway:test-pipeline   write ci-local.sh and run a stage in Docker
|   php artisan slipway:tia             add pest()->tia() to an existing tests/Pest.php
|
| Keep this file free of closures so `php artisan config:cache` keeps working.
| Secrets are referenced by NAME only. Never put a secret value in this file.
|
*/

return [

    // Shown as the pipeline name on the provider.
    'name' => 'CI',

    // Which providers to generate. Each can override the output `path`, add `options`
    // specific to that provider, or merge extra YAML through `raw`. In `raw`, maps merge,
    // lists replace, 'key' => null removes a generated key, and 'steps+' / '+steps' append
    // to / prepend to a generated list. A raw job id that Slipway does not generate fails
    // compilation unless it is a complete job.
    'drivers' => [
        'github' => ['enabled' => true],
        'bitbucket' => ['enabled' => false],
        'gitlab' => ['enabled' => false],
        'circleci' => ['enabled' => false],
    ],

    // true: a feature the provider cannot express makes compilation fail.
    // false: it is left out and reported as a warning.
    'strict' => false,

    // Adds a job that fails the build when the committed YAML no longer matches this file.
    'guard' => true,

    // true: the project commits composer.lock (applications). The Composer cache is keyed on it and
    // `composer audit` checks it. Set false for libraries, which do not commit a lock file.
    'lockfile' => true,

    // PHP versions. Stages marked `matrix => true` run on all of them; other stages use the newest.
    'php' => ['8.3', '8.4', '8.5'],

    // Node version for steps that build front-end assets. null = the project has no Node build.
    'node' => null,

    // Exact Bun version for build-assets preset bun, e.g. '1.2.21'.
    // 'bun' => '1.2.21',

    // PHP extensions (setup-php on GitHub; compiled into the image on Bitbucket and GitLab).
    // 'extensions' => ['mbstring', 'dom', 'curl', 'libxml', 'zip', 'pcntl', 'pdo', 'bcmath', 'intl', 'exif', 'pdo_sqlite'],

    'triggers' => [
        'push' => ['main'],            // branches (globs allowed); false disables
        'tags' => [],                  // e.g. ['v*'] to build and release on tags
        'pull_request' => true,        // true, false, or a list of target branches
        'schedule' => [],              // cron expressions (UTC), e.g. ['0 3 * * 1']
        'manual' => false,             // allow starting a run by hand
        'paths_ignore' => [],          // e.g. ['docs/**', '*.md'] (GitHub only)
    ],

    // Cancel runs that a newer push has made obsolete (saves minutes and money).
    'concurrency' => ['cancel_superseded' => true],

    // Default job timeout in minutes. A stuck job should not burn a runner for hours.
    'timeouts' => ['default' => 20],

    // Cache dependencies (Composer, npm, Bun) and tool results (PHPStan, Pint, Pest) between runs.
    // A map turns parts off or adds directories: ['dependencies' => true, 'tools' => true, 'paths' => ['.phpstan-cache']].
    'cache' => true,

    // One job named this that needs every CI job and fails if any failed or was cancelled.
    // Require only this check in branch protection; renaming or splitting jobs then never strands it.
    'gate' => false, // e.g. 'CI passed'

    // Service versions and options, for every job that uses the service.
    // 'services' => ['mysql' => ['version' => '8.0', 'tmpfs' => true]],

    // Non-secret environment variables for every job.
    'env' => [],

    /*
    |--------------------------------------------------------------------------
    | Stages
    |--------------------------------------------------------------------------
    |
    | Stages run in order; the jobs inside one stage run in parallel.
    | A step is a built-in alias, a class implementing PipelineStep, or an inline command.
    |
    |   'pint'                                  an alias
    |   'larastan' => ['level' => 6]            an alias with options
    |   ['run' => 'php artisan lint:routes']    an inline command (POSIX sh)
    |
    | Inline commands take: run, name, env, secrets, services, runner, cache (extra paths).
    | Every alias also takes runner and cache, which configure the job the step runs in.
    |
    | Built-in aliases: pint, larastan, composer-validate, composer-audit, npm-audit,
    |                   npm-test, rector, secret-scan, pest, phpunit, infection,
    |                   build-assets, build-artifact, sentry
    |
    | pest tia: ['tia' => true] writes .github/workflows/tia-baseline.yml (GitHub only).
    |   The baseline uses --parallel when the pest step does, unless tia.parallel is set.
    | build-assets presets: npm (default), vite (npx vite build unless script is set), bun (needs 'bun' => '1.2.21').
    |
    | pest: 'parallel' => 4 (processes), 'shards' => 3 (one job per shard, named "Test (1/3)").
    | pint, larastan: 'diff_only' => true checks only the files a pull request changes.
    |
    | Stage options: matrix, php, parallel (one job per step), services, timeout, on, env,
    |                runner (a runs-on label, or ['github' => ..., 'gitlab' => [...], 'circleci' => ..., 'bitbucket' => '2x']),
    |                shards ($SLIPWAY_SHARD and $SLIPWAY_SHARD_TOTAL for your own commands), cache (extra paths).
    |
    */
    'stages' => [
        'quality' => ['pint', 'larastan', 'composer-audit', 'secret-scan'],

        'test' => [
            'matrix' => true,
            'steps' => [
                'pest',
                // 'pest' => ['parallel' => true, 'services' => ['mysql', 'redis']],
            ],
        ],
    ],

    /*
    |--------------------------------------------------------------------------
    | Environments (continuous delivery)
    |--------------------------------------------------------------------------
    |
    | Add a 'build' stage with 'build-artifact', then define where it deploys.
    | `php artisan slipway:init --preset=deploy` writes a complete working example.
    |
    */
    'environments' => [],

    /*
    |--------------------------------------------------------------------------
    | Policies (policy as code)
    |--------------------------------------------------------------------------
    |
    | Rules checked at compile time. A violation stops compilation, so a risky
    | pipeline cannot be merged unnoticed. Add your own by implementing Policy.
    |
    | audit-before-production, tests-before-deploy, approval-for-production,
    | verify-production, rollback-for-production
    |
    */
    'policies' => [
        // 'tests-before-deploy',
    ],

    // Every secret the pipeline reads, by NAME. Anything used but not declared fails compilation.
    'secrets' => [],

    // 'notifications' => ['slack' => ['secret' => 'SLACK_WEBHOOK', 'on' => ['failure']]],

];
