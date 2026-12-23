# Changelog

All notable changes are documented here. The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/)
and the project follows [Semantic Versioning](https://semver.org/).

## [1.12] - 2026-12-23

Run `slipway:compile` once after upgrading and commit the result. SSH deploys change on every provider, GitHub deploy
jobs gain a first step, and pipelines with a stage limited by `on` get different job dependencies. Some configurations
that compiled before are now refused, because what they relied on did not hold:

- `tests-before-deploy` and `audit-before-production` no longer accept a check that does not run when the deploy runs.
- A secret read in an `env` map or a `raw` override has to be listed under `secrets`.
- `slipway:scan` finds more, so it may fail on files that passed before.

### Security

- `tests-before-deploy` and `audit-before-production` counted a stage that `on` keeps out of the deploy's run, such as
  tests that only run on pull requests. They now need a check in every run that deploys.
- `slipway:scan --changed` passed when git could not read the repository, for example because of its "dubious ownership"
  check in a container. It now fails and shows what git said.
- `slipway:scan --changed` reads the staged content too. A credential that was staged and then edited out of the working
  copy would still have been committed.
- `slipway:scan` names the text files it did not read, because they are over 1 MB or not readable.
- GitHub compares names in an `if` without looking at case, so with `push` on every branch a branch called `Main` could
  deploy what belongs to `main`. The first step of a GitHub deploy job now compares the branch or tag exactly.
- `declared-secrets` sees secrets read through `${{ secrets.NAME }}` in `env` and `raw`. Expressions that read secrets
  without naming them, such as `toJSON(secrets)`, are rejected in `env` and reported in `raw`.
- With policies configured, compiling warns when `raw` changes something they check, such as the `needs` or `if` of a job.
- SSH deploys keep the key and the host keys in a temporary directory. They used to replace `~/.ssh/known_hosts`, which
  outlives the job on a self-hosted runner. A later step of your own that relied on that file has to write it itself.

### Added

- `slipway:run`, `slipway:checks` and `slipway:doctor` are registered. They were in 1.11 but could not be called.
  `slipway:run` leaves the `APP_KEY` in your `.env` and your dev dependencies alone, passes the job's `env`, and stops at
  the first failing line. `slipway:doctor` no longer calls a name missing when `gh` could not list the names.
- `slipway:scan` finds copies of env files (`.env.backup`, `.env.prod`), a Laravel `APP_KEY`, an AWS secret access key and
  a password in a connection URL. Templates, encrypted env files, test keys and local hosts are left alone.

### Fixed

- A stage limited by `on` no longer stops the stages and deploys after it. On GitHub they were skipped, and on CircleCI
  they did not start, in every run the limited stage was not part of. They now also wait for the stage before it.
- An environment with `after` and its own `branch` or `tag` waits for the CI stages itself, and compiling says so.
- `<<` in a CircleCI command, such as the heredocs of an SSH deploy, is escaped. CircleCI rejected the whole file.
- A `${{ }}` value in single quotes of a GitHub `run` command reached the command as the name of a variable. In a heredoc
  with a quoted delimiter, where nothing expands, compiling fails and says why.
- `secrets` and `tools` of the `command` deployer give a configuration error when they are not a list.

## [1.11] - 2026-12-18

Run `slipway:compile` once after upgrading and commit the result. Built-in tool result caches are on by default, so
jobs that run Pint, Larastan, Pest or PHPUnit gain a cache step and cache flags, and a provider file that leaves a
feature out gains a header comment saying so. Configurations keep their config hash. Pint 1.15 or later is needed for
its cache; set `'cache' => ['tools' => false]` to keep the previous commands. The caches live in `.slipway-cache/`:
add it to `.gitignore` if you run the CI commands on your machine.

### Added

- `raw` overrides can remove and extend: `'key' => null` removes a generated key, `'steps+' => [...]` appends to a
  generated list and `'+steps' => [...]` prepends to it.
- The final YAML is checked before it is written, after `raw` is merged. A `raw` entry for a job id Slipway does not
  generate fails compilation unless it is a complete job, naming the generated jobs and the likely match. GitHub jobs
  need `runs-on` and `steps` and valid `needs`; GitLab jobs need a `script` and a listed `stage`; Bitbucket steps need a
  `script` and defined caches and services; CircleCI jobs need an executor and `steps`, and workflow `requires` must exist.
- `slipway:check` runs actionlint on the generated GitHub workflows when it is installed (`--no-actionlint` skips it).
- Test sharding: `'pest' => ['shards' => 3]`, or `'shards' => 3` on a stage for your own commands. Jobs are named
  `Test (1/3)`, and `Test (PHP 8.4, 1/3)` in a PHP matrix. GitHub gets a matrix, GitLab `parallel:matrix`, Bitbucket one
  parallel step per shard and CircleCI `parallelism`. Commands read `$SLIPWAY_SHARD` and `$SLIPWAY_SHARD_TOTAL`.
- `'pest' => ['parallel' => 4]` runs four processes (`--processes=4`).
- `'gate' => 'CI passed'` (or `true`) adds one job that needs every CI job and fails if any of them failed or was
  cancelled, so branch protection can require a single stable check. Deploy jobs are not part of it.
- `slipway:compile` warns when GitHub check names change and lists the required status checks to update.
- Inline `run` steps accept `services`, `runner` and `cache`. Every step accepts `runner` and `cache` for the job it runs in.
- Service options: `'services' => ['mysql' => ['version' => '8.0', 'tmpfs' => true]]` on a step, a stage or the top level
  (defaults for every job). `image` replaces the whole image. `tmpfs` keeps the health check and applies on GitHub
  Actions and local runs.
- `runner` on a stage or step: a GitHub `runs-on` label, or a map per provider (GitHub `runs-on`, GitLab `tags`,
  CircleCI `resource_class`, Bitbucket `size`).
- Result caches for Larastan (PHPStan `tmpDir`, or `tmp_dir` when your config sets one), Pint (`--cache-file`) and
  Pest/PHPUnit (`--cache-directory`), kept per job, shard and commit. `cache` also takes a map:
  `['dependencies' => true, 'tools' => true, 'paths' => [...]]`; stages and steps take `cache` paths too.
- `diff_only` on Pint and Larastan checks only the PHP files a pull request changes, with the full history fetched
  (GitHub `fetch-depth: 0`, GitLab `GIT_DEPTH: 0`, Bitbucket `clone.depth: full`).
- `slipway:explain` says which jobs load a coverage driver, and shows shards, runners, caches and the gate.
- Features left out because `strict` is false are listed in a box at the end of `slipway:compile` and in a header
  comment of the provider's file.
- `Contracts\CachesResults` and `Contracts\ReportsDiagnostics` for custom steps and drivers.
- Documentation: inline steps and step keys, raw overrides and job ids, provider behaviour for concurrency and
  caches, Pest TIA in CI, and a "Speed up CI" guide.

### Changed

- `${{ }}` in a GitHub `run` command: safe values (`matrix.*`, `strategy.*`, `vars.*`, `github.sha`, `github.run_id` and
  other fixed `github.*` values) are moved into the step's `env` and read as `$SLIPWAY_<NAME>`. Secrets, untrusted values
  (`github.event.*`, `github.head_ref`, `inputs.*`) and anything else are still rejected, each with what to do instead.
  Other providers warn that they do not evaluate `${{ }}`.
- `'key' => null` in `raw` now removes a key that the generated YAML has. It still adds `key: null` when it does not.

## [1.10] - 2026-11-18

Run `slipway:compile` once after upgrading and commit the result. The GitHub Actions output changes,
so `slipway:check` reports committed GitHub workflows as out of date until they are regenerated.
Self-hosted GitHub runners need Actions Runner 2.327.1 or later.

### Changed

- GitHub Actions defaults move to their Node.js 24 majors: `actions/checkout@v7`, `actions/cache@v6`,
  `actions/setup-node@v7`, `actions/upload-artifact@v7` and `actions/download-artifact@v8`. GitHub
  removed Node.js 20 from hosted runners. Actions pinned through `drivers.github.options.pins` keep
  their pins; run `slipway:pin` to resolve SHAs for the new majors.
- `actions/setup-node` is given `package-manager-cache: false`. Since v5 it caches on its own when
  `package.json` names a package manager, which added a cache Slipway did not configure, even with
  `'cache' => false`.
- `slipway:init` presets and the published config test PHP 8.3, 8.4 and 8.5.

### Fixed

- `Slipway::VERSION` reported `1.8` in the 1.9 release. A test now keeps it equal to the newest
  release in this changelog.
- The Composer description and README name CircleCI, and the README commit example includes `.circleci`.
- The Composer archive no longer ships the test suite, CI files or README images.

## [1.9] - 2026-11-15

### Added

- `slipway:init` asks which branch pushes should run on. Pass `--branch=develop` (or `master`, `release/1.9`, or any other branch name) to skip the prompt. `--no-interaction` keeps `main`. The deploy preset uses that same branch for staging.

### Fixed

- The package preset no longer lists PHP 8.2. Slipway requires PHP 8.3, so a library matrix on 8.2 could not install it.

## [1.8] - 2026-10-17

### Added

- Local runs warn when `git status --porcelain` is not empty. `slipway:test-pipeline --clean` and
  `./ci-local.sh --clean` clone `HEAD` into a detached worktree so uncommitted files cannot produce
  a false pass. Secrets still come from the project's `.env`.
- Pest TIA: `'pest' => ['tia' => true]` writes `.github/workflows/tia-baseline.yml` (GitHub only)
  following [Pest's TIA workflow](https://pestphp.com/docs/tia). The pull-request test command stays
  a full suite. `php artisan slipway:tia` adds `pest()->tia()->locally()->baselined()` to
  `tests/Pest.php`. Removing `tia` does not delete an already committed baseline workflow; delete
  `.github/workflows/tia-baseline.yml` yourself.
- `build-assets` presets: `npm` (default), `vite`, and `bun`. Bun needs `'bun' => '1.2.21'` (exact
  version) and is installed from GitHub Releases after checksum verification.
- Step `sentry`: injects and uploads source maps with the locked `@sentry/cli` (`org`, `project`,
  optional `path` and `token`). Put it after `build-assets` in the same stage.

### Fixed

- CircleCI Bun caches are keyed on the one lockfile that exists (`bun.lock` or `bun.lockb`). Checksum of a missing file was failing the job before `bun install`.
- GitHub Bun setup installs into `$HOME/.bun/bin` and appends that directory to `$GITHUB_PATH`. The root install into `/usr/local/bin` stays in container jobs.
- `slipway:tia` writes into the package working directory under Testbench, appends only to an existing Pest file, and ignores comments and unrelated `->tia(` calls.
- `slipway:pin` also reads `.github/workflows/tia-baseline.yml`.
- A Pest TIA baseline uses `--parallel` when the Pest step does. An explicit `tia.parallel` that the Pest step does not use is a compile warning.
- `build-assets` preset `vite` without `script` warns that the step runs `npx vite build`.
- Sentry source-map upload sets `--release` from `SENTRY_RELEASE` or the CI commit SHA.
- `./ci-local.sh --clean` prunes a worktree registration when `git worktree remove` fails. A dirty-tree warning is printed before the Docker check.

## [1.7] - 2026-10-12

### Added

- `slipway:test-pipeline`: writes `ci-local.sh` from `config/slipway.php` and runs a pipeline stage locally in Docker.
  Interactive terminals prompt for driver, stage and PHP version, then run after writing. `--no-run` writes the script
  only; `--no-interaction` needs `--driver` when more than one provider is configured. Warns if Docker is not on PATH;
  `--run` fails instead of starting containers when it is missing.

## [1.6] - 2026-10-11

### Added

- CircleCI pipeline file for the package's own CI.
- Step `infection`: opt-in mutation testing with Infection (`min_msi`, `min_covered_msi`, `threads`, `config`, `git_diff`, `only_covering_tests`). Not added to the default presets.

## [1.5] - 2026-10-11

### Added

- CircleCI driver (`circleci`).

## [1.4] - 2026-10-10

### Changed

- Secret scanner improvements.

## [1.3] - 2026-10-10

### Added

- Secret scanner skip paths for generated and vendor folders.

## [1.2] - 2026-10-09

### Added

- `cloud` deployer: triggers a Laravel Cloud deploy hook for the commit that passed CI (`secret`, `commit`).
- Steps `composer-validate`, `npm-test` and `rector` (dry run only).
- `slipway:pin`: resolves the GitHub Actions a workflow uses to commit SHAs, ready to paste into the `pins` option.
- In `strict` mode, compiling warns about GitHub Actions that are not pinned to a commit.
- README recipes for Ploi, Coolify, Dokploy (`webhook`), Kamal and Deployer (`command`).
- Laravel Pint is now part of the package's own quality checks.

### Changed

- Node.js on Bitbucket and GitLab is installed from the official nodejs.org tarball and verified against the
  published `SHASUMS256.txt`, replacing the NodeSource setup script.

## [1.1] - 2026-10-09

Hardening release. Run `slipway:compile` once after upgrading: the generated header and config hash no longer
contain the Slipway version, so upgrading Slipway will not make committed pipelines stale again.

### Changed

- SSH deploys run in batch mode with connection timeouts and keep-alives, remove the deploy key from the runner
  when the script ends, and treat pruning old releases as best effort.
- The Composer installer is verified against its published checksum before it runs on container providers.
  Downloaded setup scripts are executed only after a successful download.
- Drift detection ignores Windows line endings.
- The secret scanner reads the files git tracks, so a local gitignored `.env` is no longer reported.
- Credential findings in generated output are reported together with configuration errors.

### Fixed

- Anchored validation patterns accepted a trailing newline; hosts, users and similar values with one are rejected.
- PHP 8.5 deprecation of `curl_close()` in the health checker.

## [1.0] - 2026-10-09

First stable release. Requires PHP 8.3+ and Laravel 11, 12 or 13.

### Added

- Compile `config/slipway.php` (or `slipway.php` in a library) to GitHub Actions, Bitbucket Pipelines and GitLab CI.
- Deterministic output with a config hash in the header, and a `slipway-guard` job that fails CI when the committed
  YAML is stale or hand-edited.
- Commands: `slipway:init`, `compile`, `check`, `validate`, `explain`, `drivers`, `scan`, `verify`.
- Presets: `app`, `deploy` and `package` (library, run through Orchestra Testbench).
- Built-in steps: `pint`, `larastan`/`phpstan`, `composer-audit`, `npm-audit`, `secret-scan`, `pest`, `phpunit`,
  `build-assets`, `build-artifact`; inline commands; custom steps by class.
- Build once, deploy everywhere: one `slipway-build.tar.gz` artifact promoted through environments.
- Deployers: `ssh` (releases, shared `.env`/`storage`, atomic `current` symlink, verified host keys), `vapor`, `forge`,
  `envoyer`, `webhook`, `command`.
- Post-deploy HTTP verification with retries and automatic rollback; the job still fails after a rollback.
- Policy as code: `declared-secrets`, `tests-before-deploy`, `audit-before-production`, `approval-for-production`,
  `verify-production`, `rollback-for-production`; custom policies.
- Secrets referenced by name only, with a credential scanner over the config, the generated output and the repository.
- Slack and Microsoft Teams notifications.
- Provider capability matrix, `strict` mode, and per-driver `path`, `options` and `raw` overrides.
- `lockfile` option for libraries that do not commit `composer.lock`.
- Public extension points: `Driver`, `PipelineStep`, `Policy`, `Deployer`, plus a reusable driver conformance suite.
