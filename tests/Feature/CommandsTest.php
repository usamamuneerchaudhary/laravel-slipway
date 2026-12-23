<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\TestCase;
use Usamamuneerchaudhary\Slipway\DriverManager;
use Usamamuneerchaudhary\Slipway\Local\DockerDetector;
use Usamamuneerchaudhary\Slipway\SlipwayServiceProvider;
use Usamamuneerchaudhary\Slipway\Support\Actionlint;
use Usamamuneerchaudhary\Slipway\Support\ActionPins;
use Usamamuneerchaudhary\Slipway\Support\GitHubDoctor;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;

/**
 * Laravel integration tests (require orchestra/testbench).
 * The framework-free core is covered by tests/Unit and tests/Conformance.
 */
final class CommandsTest extends TestCase
{
    /** @var list<string> */
    private array $cleanup = [];

    protected function getPackageProviders($app): array
    {
        return [SlipwayServiceProvider::class];
    }

    /**
     * These tests create and delete files under the application's base path. That must be Testbench's
     * throw-away skeleton, never this package's own checkout (whose .github/ holds the real workflow).
     */
    private function basePathIsDisposable(): bool
    {
        $base = realpath($this->app->basePath());

        return $base !== false && $base !== realpath(dirname(__DIR__, 2));
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (! $this->basePathIsDisposable()) {
            $this->markTestSkipped('The application base path is the package root; refusing to touch it.');
        }

        foreach (['config/slipway.php', '.github', 'bitbucket-pipelines.yml', '.gitlab-ci.yml', 'ci-local.sh', 'tests/slipway-tia.php'] as $path) {
            Fixture::remove($this->app->basePath($path));
        }
    }

    protected function tearDown(): void
    {
        // tearDown still runs after a skip in setUp(), so it needs the same guard.
        if ($this->app !== null && $this->basePathIsDisposable()) {
            foreach (['config/slipway.php', '.github', 'bitbucket-pipelines.yml', '.gitlab-ci.yml', 'ci-local.sh', 'tests/slipway-tia.php'] as $path) {
                Fixture::remove($this->app->basePath($path));
            }
        }
        foreach ($this->cleanup as $dir) {
            Fixture::remove($dir);
        }

        parent::tearDown();
    }

    public function test_the_service_provider_registers_every_command_and_the_container_bindings(): void
    {
        $registered = array_keys(Artisan::all());

        foreach (['init', 'compile', 'check', 'validate', 'explain', 'drivers', 'scan', 'verify', 'pin', 'test-pipeline', 'tia', 'run', 'checks', 'doctor'] as $name) {
            $this->assertContains("slipway:{$name}", $registered);
        }

        $this->assertInstanceOf(DriverManager::class, $this->app->make(DriverManager::class));
        $this->assertSame($this->app->make('slipway.steps'), $this->app->make('slipway.steps'), 'registries are shared singletons');
    }

    public function test_every_command_class_is_registered(): void
    {
        $registered = array_map(static fn (object $command): string => $command::class, Artisan::all());

        foreach (glob(dirname(__DIR__, 2) . '/src/Console/*Command.php') ?: [] as $file) {
            $class = 'Usamamuneerchaudhary\\Slipway\\Console\\' . basename($file, '.php');
            if (! (new \ReflectionClass($class))->isAbstract()) {
                $this->assertContains($class, $registered);
            }
        }
    }

    public function test_run_executes_a_stage_and_stops_at_the_first_failing_line(): void
    {
        $out = $this->app->basePath('slipway-run.txt');
        $this->cleanup[] = $out;
        config()->set('slipway', Fixture::minimal([
            'env' => ['GREETING' => 'hello'],
            'stages' => ['quality' => ['php' => false, 'steps' => [['run' => "printf %s \"\$GREETING\" > slipway-run.txt\nfalse\nprintf no > slipway-run.txt"]]]],
        ]));

        $this->artisan('slipway:run')->assertExitCode(1);
        $this->assertSame('hello', file_get_contents($out));
    }

    public function test_run_rejects_an_unknown_stage(): void
    {
        config()->set('slipway', Fixture::minimal());

        $this->artisan('slipway:run', ['stage' => 'nope'])->expectsOutputToContain('Unknown stage [nope]')->assertExitCode(1);
    }

    public function test_checks_prints_the_required_status_checks(): void
    {
        config()->set('slipway', Fixture::minimal(['gate' => 'CI passed']));

        $this->artisan('slipway:checks')->expectsOutputToContain('CI passed')->assertExitCode(0);
    }

    public function test_doctor_reports_missing_names(): void
    {
        config()->set('slipway', Fixture::minimal([
            'environments' => ['production' => ['branch' => 'main', 'via' => 'forge']],
            'secrets' => ['FORGE_DEPLOY_URL'],
        ]));
        $this->app->instance(GitHubDoctor::class, new GitHubDoctor(static fn (array $args): array => [
            'exit' => 0,
            'stdout' => $args[0] === 'repo' ? 'acme/app' : ($args[0] === 'api' ? 'production' : ''),
            'stderr' => '',
        ]));

        $this->artisan('slipway:doctor')
            ->expectsOutputToContain('Secret [FORGE_DEPLOY_URL] is missing')
            ->assertExitCode(1);
    }

    public function test_init_writes_the_config_and_refuses_to_overwrite_it(): void
    {
        $this->artisan('slipway:init', ['--preset' => 'app', '--driver' => ['github'], '--no-interaction' => true])->assertExitCode(0);
        $this->assertFileExists($this->app->basePath('config/slipway.php'));
        $this->assertStringContainsString("'push' => ['main'],", (string) file_get_contents($this->app->basePath('config/slipway.php')));

        $this->artisan('slipway:init', ['--no-interaction' => true])->assertExitCode(1);
        $this->artisan('slipway:init', ['--force' => true, '--no-interaction' => true])->assertExitCode(0);
    }

    public function test_init_asks_which_branch_ci_should_run_on(): void
    {
        $this->artisan('slipway:init', ['--preset' => 'app', '--driver' => ['github']])
            ->expectsQuestion('Which branch should CI run on?', 'develop')
            ->expectsOutputToContain('branch: develop')
            ->assertExitCode(0);

        $contents = (string) file_get_contents($this->app->basePath('config/slipway.php'));
        $this->assertStringContainsString("'push' => ['develop'],", $contents);
        $this->assertStringNotContainsString("'push' => ['main'],", $contents);
    }

    public function test_init_writes_a_branch_passed_on_the_command_line(): void
    {
        $this->artisan('slipway:init', ['--preset' => 'deploy', '--branch' => 'release/1.9'])
            ->expectsOutputToContain('branch: release/1.9')
            ->assertExitCode(0);

        $contents = (string) file_get_contents($this->app->basePath('config/slipway.php'));
        $this->assertStringContainsString("'push' => ['release/1.9'],", $contents);
        $this->assertStringContainsString("'branch' => 'release/1.9',", $contents);
    }

    public function test_init_rejects_a_branch_that_would_break_the_generated_php(): void
    {
        $this->artisan('slipway:init', ['--branch' => "main'; phpinfo();//", '--no-interaction' => true])
            ->expectsOutputToContain('is not a branch name')
            ->assertExitCode(1);

        $this->assertFileDoesNotExist($this->app->basePath('config/slipway.php'));
    }

    public function test_init_rejects_an_unknown_preset(): void
    {
        $this->artisan('slipway:init', ['--preset' => 'nope'])->assertExitCode(1);
    }

    public function test_compile_writes_the_pipeline_files(): void
    {
        config(['slipway' => Fixture::minimal(['drivers' => ['github' => true, 'gitlab' => true]])]);

        $this->artisan('slipway:compile')->assertExitCode(0);

        $this->assertFileExists($this->app->basePath('.github/workflows/slipway.yml'));
        $this->assertFileExists($this->app->basePath('.gitlab-ci.yml'));
    }

    public function test_compile_dry_run_writes_nothing(): void
    {
        config(['slipway' => Fixture::minimal()]);

        $this->artisan('slipway:compile', ['--dry-run' => true])->assertExitCode(0);

        $this->assertFileDoesNotExist($this->app->basePath('.github/workflows/slipway.yml'));
    }

    public function test_check_is_the_drift_guard(): void
    {
        config(['slipway' => Fixture::minimal()]);

        $this->artisan('slipway:check')->assertExitCode(1);          // nothing generated yet
        $this->artisan('slipway:compile')->assertExitCode(0);
        $this->artisan('slipway:check')->assertExitCode(0);          // up to date

        file_put_contents($this->app->basePath('.github/workflows/slipway.yml'), "# hand edit\n", FILE_APPEND);
        $this->artisan('slipway:check')->assertExitCode(1);          // tampered
    }

    public function test_invalid_configuration_is_reported_and_fails(): void
    {
        config(['slipway' => ['stages' => []]]);

        $this->artisan('slipway:validate')->expectsOutputToContain('stages: required')->assertExitCode(1);
        $this->artisan('slipway:compile')->assertExitCode(1);
    }

    public function test_validate_and_explain_succeed_for_a_valid_configuration(): void
    {
        config(['slipway' => Fixture::full()]);

        $this->artisan('slipway:validate')->assertExitCode(0);
        $this->artisan('slipway:explain')->expectsOutputToContain('Pipeline "Acme CI"')->assertExitCode(0);
    }

    public function test_drivers_lists_the_capability_matrix(): void
    {
        $this->artisan('slipway:drivers')->assertExitCode(0);
    }

    public function test_scan_fails_when_a_credential_is_committed(): void
    {
        $dir = Fixture::tempDir();
        $this->cleanup[] = $dir;

        $this->artisan('slipway:scan', ['--path' => $dir])->assertExitCode(0);

        file_put_contents($dir . '/notes.txt', 'token ' . 'ghp_' . str_repeat('aB3dE6', 7) . "\n");
        $this->artisan('slipway:scan', ['--path' => $dir])->assertExitCode(1);
    }

    public function test_scan_groups_findings_by_file_and_summarises_the_run(): void
    {
        $dir = Fixture::tempDir();
        $this->cleanup[] = $dir;
        $token = 'ghp_' . str_repeat('aB3dE6', 7);

        file_put_contents($dir . '/a.txt', "ok\ntoken {$token}\n");
        file_put_contents($dir . '/.env', "APP_KEY=base64:abc\n");

        $exitCode = Artisan::call('slipway:scan', ['--path' => $dir]);
        $output = Artisan::output();

        $this->assertSame(1, $exitCode);

        foreach (['FAIL', 'a.txt', 'line 2', 'GitHub token', 'Committed credentials file', '2 potential credentials in 2 files', '2 files scanned', 'How to fix'] as $expected) {
            $this->assertStringContainsString($expected, $output);
        }

        $this->assertStringNotContainsString($token, $output);
    }

    public function test_scan_reports_a_clean_run_with_the_number_of_files_scanned(): void
    {
        $dir = Fixture::tempDir();
        $this->cleanup[] = $dir;
        file_put_contents($dir . '/readme.txt', "hello\n");

        $exitCode = Artisan::call('slipway:scan', ['--path' => $dir]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('PASS', $output);
        $this->assertStringContainsString('No credentials found', $output);
        $this->assertStringContainsString('1 file scanned', $output);
    }

    public function test_scan_names_the_files_it_could_not_read(): void
    {
        $dir = Fixture::tempDir();
        $this->cleanup[] = $dir;
        file_put_contents($dir . '/dump.sql', str_repeat("insert\n", 200_000));

        $exitCode = Artisan::call('slipway:scan', ['--path' => $dir]);
        $output = Artisan::output();

        $this->assertSame(0, $exitCode);
        $this->assertStringContainsString('1 file not scanned', $output);
        $this->assertStringContainsString('dump.sql (larger than 1 MB)', $output);
    }

    public function test_scan_changed_requires_git_and_base_requires_changed(): void
    {
        $dir = Fixture::tempDir();
        $this->cleanup[] = $dir;

        $this->artisan('slipway:scan', ['--path' => $dir, '--changed' => true])
            ->expectsOutputToContain('git repository')
            ->assertExitCode(1);

        $this->artisan('slipway:scan', ['--path' => $dir, '--base' => 'main'])
            ->expectsOutputToContain('--changed')
            ->assertExitCode(1);
    }

    public function test_scan_changed_only_looks_at_changed_files(): void
    {
        $dir = Fixture::tempDir();
        $this->cleanup[] = $dir;
        exec('git -C ' . escapeshellarg($dir) . ' init -q 2>&1', $output, $code);

        if ($code !== 0) {
            $this->markTestSkipped('git is not available.');
        }

        file_put_contents($dir . '/notes.txt', 'token ' . 'ghp_' . str_repeat('aB3dE6', 7) . "\n");

        $this->artisan('slipway:scan', ['--path' => $dir, '--changed' => true])->assertExitCode(1);
    }

    public function test_pin_prints_the_commit_shas_for_every_unpinned_action(): void
    {
        $sha = str_repeat('a1', 20);
        $this->app->instance(ActionPins::class, new ActionPins(static fn (string $action, string $ref): ?string => $sha));
        config(['slipway' => Fixture::minimal()]);

        $this->artisan('slipway:pin')
            ->expectsOutputToContain("'actions/checkout' => '{$sha}', // v7")
            ->assertExitCode(0);
    }

    public function test_pin_reports_actions_that_cannot_be_resolved(): void
    {
        $this->app->instance(ActionPins::class, new ActionPins(static fn (string $action, string $ref): ?string => null));
        config(['slipway' => Fixture::minimal()]);

        $this->artisan('slipway:pin')->expectsOutputToContain('Could not resolve')->assertExitCode(1);
    }

    public function test_pin_needs_the_github_driver(): void
    {
        config(['slipway' => Fixture::minimal(['drivers' => ['github' => false, 'gitlab' => true]])]);

        $this->artisan('slipway:pin')->expectsOutputToContain('GitHub driver is not enabled')->assertExitCode(1);
    }

    public function test_pin_has_nothing_to_do_when_every_action_is_already_pinned(): void
    {
        $sha = str_repeat('b2', 20);
        $pins = ['actions/checkout' => $sha, 'actions/cache' => $sha, 'shivammathur/setup-php' => $sha, 'actions/setup-node' => $sha, 'actions/upload-artifact' => $sha, 'actions/download-artifact' => $sha];
        config(['slipway' => Fixture::minimal(['drivers' => ['github' => ['options' => ['pins' => $pins]]]])]);

        $this->artisan('slipway:pin')->expectsOutputToContain('already pinned')->assertExitCode(0);
    }

    public function test_verify_reports_unknown_environments(): void
    {
        config(['slipway' => Fixture::full()]);

        $this->artisan('slipway:verify', ['environment' => 'nope'])->assertExitCode(1);
    }

    public function test_test_pipeline_writes_an_executable_script_and_refuses_to_overwrite_it(): void
    {
        config(['slipway' => Fixture::minimal()]);

        $this->artisan('slipway:test-pipeline', ['--no-interaction' => true])->assertExitCode(0);

        $path = $this->app->basePath('ci-local.sh');
        $this->assertFileExists($path);
        $this->assertTrue(is_executable($path));
        $this->assertStringContainsString('docker run', (string) file_get_contents($path));

        $this->artisan('slipway:test-pipeline', ['--no-interaction' => true])->expectsOutputToContain('--force')->assertExitCode(1);
        $this->artisan('slipway:test-pipeline', ['--no-interaction' => true, '--force' => true])->assertExitCode(0);
    }

    public function test_test_pipeline_rejects_an_unknown_driver(): void
    {
        config(['slipway' => Fixture::minimal(['drivers' => ['github' => true, 'acme' => ['enabled' => false]]])]);

        $this->artisan('slipway:test-pipeline', ['--driver' => 'acme', '--no-interaction' => true])
            ->expectsOutputToContain('Unknown driver')
            ->assertExitCode(1);
    }

    public function test_test_pipeline_requires_driver_when_several_are_configured_without_a_tty(): void
    {
        config(['slipway' => Fixture::minimal(['drivers' => ['github' => true, 'gitlab' => true]])]);

        $this->artisan('slipway:test-pipeline', ['--no-interaction' => true])
            ->expectsOutputToContain('--driver')
            ->assertExitCode(1);
    }

    public function test_test_pipeline_asks_which_provider_to_emulate_when_interactive(): void
    {
        config(['slipway' => Fixture::minimal(['drivers' => ['github' => true, 'gitlab' => true]])]);

        $this->artisan('slipway:test-pipeline', ['--no-run' => true])
            ->expectsChoice('Which provider should this local run emulate?', 'gitlab', ['github', 'gitlab'])
            ->assertExitCode(0);

        $this->assertStringContainsString('local pipeline runs (gitlab)', (string) file_get_contents($this->app->basePath('ci-local.sh')));
    }

    public function test_test_pipeline_warns_when_docker_is_missing_but_still_writes_the_script(): void
    {
        $this->app->instance(DockerDetector::class, new DockerDetector(static fn (): bool => false));
        config(['slipway' => Fixture::minimal()]);

        $this->artisan('slipway:test-pipeline', ['--no-interaction' => true])
            ->expectsOutputToContain('Docker is not installed')
            ->assertExitCode(0);

        $this->assertFileExists($this->app->basePath('ci-local.sh'));
    }

    public function test_test_pipeline_run_fails_when_docker_is_missing(): void
    {
        $this->app->instance(DockerDetector::class, new DockerDetector(static fn (): bool => false));
        config(['slipway' => Fixture::minimal()]);

        $this->artisan('slipway:test-pipeline', ['--run' => true, '--no-interaction' => true])
            ->expectsOutputToContain('Docker is not installed')
            ->assertExitCode(1);
    }

    public function test_test_pipeline_interactive_run_fails_when_docker_is_missing(): void
    {
        $this->app->instance(DockerDetector::class, new DockerDetector(static fn (): bool => false));
        config(['slipway' => Fixture::minimal()]);

        $this->artisan('slipway:test-pipeline')
            ->expectsOutputToContain('Docker is not installed')
            ->assertExitCode(1);

        $this->assertFileExists($this->app->basePath('ci-local.sh'));
    }

    public function test_test_pipeline_clean_is_printed_on_the_run_hint(): void
    {
        config(['slipway' => Fixture::minimal()]);

        $this->artisan('slipway:test-pipeline', ['--no-run' => true, '--clean' => true, '--no-interaction' => true])
            ->expectsOutputToContain('--clean')
            ->assertExitCode(0);

        $this->assertStringContainsString('worktree add --detach', (string) file_get_contents($this->app->basePath('ci-local.sh')));
    }

    public function test_test_pipeline_run_appends_clean_to_the_executed_command(): void
    {
        $this->app->instance(DockerDetector::class, new DockerDetector(static fn (): bool => true));
        config(['slipway' => Fixture::minimal()]);

        $bin = Fixture::tempDir();
        $this->cleanup[] = $bin;
        $log = $bin . '/args';
        file_put_contents($bin . '/bash', "#!/bin/sh\nprintf '%s\\n' \"\$*\" > " . escapeshellarg($log) . "\n");
        chmod($bin . '/bash', 0755);

        $path = getenv('PATH') ?: '';
        $prefixed = $bin . PATH_SEPARATOR . $path;
        putenv('PATH=' . $prefixed);
        $_ENV['PATH'] = $prefixed;
        $_SERVER['PATH'] = $prefixed;

        try {
            $resolved = trim((string) shell_exec('command -v bash'));
            $this->assertSame($bin . '/bash', $resolved);

            $this->artisan('slipway:test-pipeline', [
                '--run' => true,
                '--clean' => true,
                '--force' => true,
                '--no-interaction' => true,
            ])->assertExitCode(0);
        } finally {
            putenv('PATH=' . $path);
            $_ENV['PATH'] = $path;
            $_SERVER['PATH'] = $path;
        }

        $args = (string) file_get_contents($log);
        $this->assertStringContainsString('ci-local.sh', $args);
        $this->assertMatchesRegularExpression('/--clean\s*$/', $args);
    }

    public function test_pin_includes_unpinned_actions_from_the_tia_baseline_workflow(): void
    {
        $sha = str_repeat('a1', 20);
        $this->app->instance(ActionPins::class, new ActionPins(static fn (string $action, string $ref): ?string => $sha));
        $pins = [
            'actions/checkout' => $sha,
            'actions/cache' => $sha,
            'shivammathur/setup-php' => $sha,
        ];
        config(['slipway' => Fixture::minimal([
            'drivers' => ['github' => ['options' => ['pins' => $pins]]],
            'stages' => ['test' => ['pest' => ['tia' => true]]],
        ])]);

        $this->artisan('slipway:pin')
            ->expectsOutputToContain("'actions/upload-artifact' => '{$sha}', // v7")
            ->assertExitCode(0);
    }

    public function test_tia_refuses_to_create_a_pest_file_that_does_not_exist(): void
    {
        $package = Fixture::tempDir();
        $this->cleanup[] = $package;
        $previous = getcwd();
        chdir($package);

        try {
            $this->artisan('slipway:tia')
                ->expectsOutputToContain('does not exist')
                ->assertExitCode(1);

            $this->assertFileDoesNotExist($package . '/tests/Pest.php');
            $this->assertFileDoesNotExist($this->app->basePath('tests/Pest.php'));
        } finally {
            if (is_string($previous)) {
                chdir($previous);
            }
        }
    }

    public function test_tia_appends_to_the_working_directory_when_testbench_base_path_is_a_skeleton(): void
    {
        $package = Fixture::tempDir();
        $this->cleanup[] = $package;
        mkdir($package . '/tests');
        $pest = $package . '/tests/Pest.php';
        file_put_contents($pest, "<?php\n\npest()->extend(TestCase::class);\n");
        $previous = getcwd();
        chdir($package);

        try {
            $this->artisan('slipway:tia', ['--filtered' => true, '--directory' => '.pest/tia'])
                ->expectsOutputToContain('Updated')
                ->assertExitCode(0);

            $contents = (string) file_get_contents($pest);
            $this->assertStringContainsString('pest()->extend(TestCase::class);', $contents);
            $this->assertStringContainsString('pest()->tia()->locally()->baselined()->filtered()->directory(\'.pest/tia\');', $contents);
            $this->assertFileDoesNotExist($this->app->basePath('tests/Pest.php'));

            $this->artisan('slipway:tia')
                ->expectsOutputToContain('already calls')
                ->assertExitCode(0);
        } finally {
            if (is_string($previous)) {
                chdir($previous);
            }
        }
    }

    public function test_tia_ignores_comments_and_unrelated_tia_calls(): void
    {
        $package = Fixture::tempDir();
        $this->cleanup[] = $package;
        mkdir($package . '/tests');
        $pest = $package . '/tests/Pest.php';
        file_put_contents($pest, <<<'PHP'
<?php

// pest()->tia()->locally()
/** @see pest()->tia() */
$runner = new stdClass();
$runner->tia('skip');

pest()->extend(TestCase::class);
PHP);
        $previous = getcwd();
        chdir($package);

        try {
            $this->artisan('slipway:tia')
                ->expectsOutputToContain('Updated')
                ->assertExitCode(0);

            $contents = (string) file_get_contents($pest);
            $this->assertStringContainsString('pest()->tia()->locally()->baselined();', $contents);
            $this->assertSame(1, preg_match_all('/pest\(\)->tia\(\)->locally\(\)->baselined\(\);/', $contents));
            $this->assertFileDoesNotExist($this->app->basePath('tests/Pest.php'));
        } finally {
            if (is_string($previous)) {
                chdir($previous);
            }
        }
    }

    public function test_tia_rejects_a_path_outside_the_project(): void
    {
        $this->artisan('slipway:tia', ['--path' => '../Pest.php'])->assertExitCode(1);
    }

    public function test_commands_explain_how_to_get_started_when_there_is_no_configuration(): void
    {
        $empty = Fixture::tempDir();
        $this->cleanup[] = $empty;
        $previous = getcwd();
        chdir($empty);

        try {
            config(['slipway' => null]);
            $this->artisan('slipway:compile')->expectsOutputToContain('slipway:init')->assertExitCode(1);
        } finally {
            chdir($previous);
        }
    }

    public function test_compile_boxes_the_features_left_out_with_strict_off(): void
    {
        config(['slipway' => Fixture::minimal(['drivers' => ['bitbucket' => true]])]);

        $this->artisan('slipway:compile')
            ->expectsOutputToContain('LEFT OUT because strict => false:')
            ->expectsOutputToContain('Bitbucket Pipelines: Cancel superseded runs')
            ->assertExitCode(0);

        $this->assertStringContainsString(
            "# LEFT OUT: Bitbucket Pipelines cannot express these, and strict is false:\n#   - Cancel superseded runs\n",
            (string) file_get_contents($this->app->basePath('bitbucket-pipelines.yml'))
        );
    }

    public function test_compile_warns_when_github_check_names_change(): void
    {
        config(['slipway' => Fixture::minimal(['stages' => ['quality' => ['pint', 'larastan'], 'test' => ['pest']]])]);
        $this->artisan('slipway:compile')->assertExitCode(0);

        config(['slipway' => Fixture::minimal(['stages' => ['quality' => ['parallel' => true, 'steps' => ['pint', 'larastan']], 'test' => ['pest']]])]);
        $this->artisan('slipway:compile')
            ->expectsOutputToContain('GitHub check names changed.')
            ->expectsOutputToContain('- Quality')
            ->expectsOutputToContain('+ Quality: Pint')
            ->expectsOutputToContain("Add 'gate' => 'CI passed'")
            ->assertExitCode(0);
    }

    public function test_check_runs_actionlint_on_github_workflows_when_it_is_installed(): void
    {
        $calls = [];
        $this->app->instance(Actionlint::class, new Actionlint(static function (array $args, string $stdin) use (&$calls): array {
            $calls[] = $args;

            return $args === ['-version']
                ? ['exit' => 0, 'stdout' => '1.7.7', 'stderr' => '']
                : ['exit' => 1, 'stdout' => ".github/workflows/slipway.yml:20:5: \"runs-on\" section is missing in job \"x\" [syntax-check]\n", 'stderr' => ''];
        }));

        config(['slipway' => Fixture::minimal()]);
        $this->artisan('slipway:compile')->assertExitCode(0);

        $this->artisan('slipway:check')
            ->expectsOutputToContain('runs-on" section is missing')
            ->assertExitCode(1);
        $this->assertContains('-stdin-filename', $calls[1]);

        $this->artisan('slipway:check', ['--no-actionlint' => true])->assertExitCode(0);
    }

    public function test_check_skips_actionlint_when_it_is_not_installed(): void
    {
        $this->app->instance(Actionlint::class, new Actionlint(static fn (array $args, string $stdin): array => ['exit' => 127, 'stdout' => '', 'stderr' => 'not found']));

        config(['slipway' => Fixture::minimal()]);
        $this->artisan('slipway:compile')->assertExitCode(0);

        $this->artisan('slipway:check')->assertExitCode(0);
    }
}
