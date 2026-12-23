<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use PHPUnit\Framework\TestCase;
use RuntimeException;
use Usamamuneerchaudhary\Slipway\Security\SecretScanner;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;

final class SecretScannerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = Fixture::tempDir();
    }

    protected function tearDown(): void
    {
        Fixture::remove($this->dir);
    }

    /** Credential-shaped values are assembled at runtime so this file never contains a real-looking secret. */
    private function samples(): array
    {
        return [
            'AWS access key ID' => 'AKIA' . 'ABCDEFGHIJKLMNOP',
            'GitHub token' => 'ghp_' . str_repeat('aB3dE6', 7),
            'GitHub fine-grained token' => 'github_pat_' . str_repeat('A1b2C3d4E5', 6),
            'GitLab token' => 'glpat-' . str_repeat('xY7z', 6),
            'Slack token' => 'xoxb-' . '1234567890-abcdefghij',
            'Slack webhook URL' => 'https://hooks.slack.com/services/' . 'T00000000/B00000000/' . 'XXXXXXXXXXXXXXXXXXXXXXXX',
            'Private key' => '-----BEGIN ' . 'RSA PRIVATE KEY-----',
            'Stripe live key' => 'sk_live_' . str_repeat('a1B2', 8),
            'Google API key' => 'AIza' . str_repeat('aB3-_', 7),
            'npm token' => 'npm_' . str_repeat('aB3dE6', 6),
        ];
    }

    public function test_it_detects_each_credential_type(): void
    {
        $scanner = new SecretScanner();

        foreach ($this->samples() as $type => $value) {
            $findings = $scanner->scanString("key = {$value}\n", 'file.txt');

            $this->assertCount(1, $findings, "{$type} was not detected");
            $this->assertSame($type, $findings[0]->type);
            $this->assertSame('file.txt:1', $findings[0]->location);
        }
    }

    public function test_findings_never_contain_the_secret(): void
    {
        $scanner = new SecretScanner();

        foreach ($this->samples() as $type => $value) {
            foreach ($scanner->scanString($value, 'f') as $finding) {
                $this->assertStringNotContainsString($value, (string) $finding, $type);
            }
        }
    }

    public function test_ordinary_text_is_not_flagged(): void
    {
        $text = "APP_NAME=Laravel\nDB_PASSWORD=\${DB_PASSWORD}\nSee https://example.com/docs and AKIA is a prefix.\nghp_short\n";

        $this->assertSame([], (new SecretScanner())->scanString($text, 'x'));
    }

    public function test_a_line_can_opt_out_with_the_ignore_marker(): void
    {
        $line = 'token ' . $this->samples()['GitHub token'] . ' // slipway-scan-ignore';

        $this->assertSame([], (new SecretScanner())->scanString($line, 'x'));
    }

    public function test_line_numbers_are_reported(): void
    {
        $findings = (new SecretScanner())->scanString("ok\nok\ntoken " . $this->samples()['GitHub token'] . "\n", 'notes.md');

        $this->assertSame('notes.md:3', $findings[0]->location);
    }

    public function test_config_values_are_scanned_recursively(): void
    {
        $findings = (new SecretScanner())->scanConfig(['stages' => ['qa' => [['run' => 'curl -H "Authorization: ' . $this->samples()['GitHub token'] . '"']]]]);

        $this->assertCount(1, $findings);
        $this->assertStringContainsString('config.stages.qa.0.run', $findings[0]->location);
    }

    public function test_literal_values_for_sensitive_env_names_are_flagged_but_references_are_not(): void
    {
        $scanner = new SecretScanner();

        $this->assertCount(1, $scanner->scanConfig(['env' => ['API_TOKEN' => 'abc123']]));
        $this->assertCount(1, $scanner->scanConfig(['env' => ['DB_PASSWORD' => 'password']]));
        $this->assertSame([], $scanner->scanConfig(['env' => ['API_TOKEN' => '$CI_TOKEN', 'APP_ENV' => 'testing', 'DB_PASSWORD' => '${DB_PASSWORD}']]));
    }

    public function test_directory_scan_finds_credentials_in_nested_files(): void
    {
        mkdir($this->dir . '/src/deep', 0775, true);
        file_put_contents($this->dir . '/src/deep/Client.php', "<?php\n\$key = '" . $this->samples()['AWS access key ID'] . "';\n");

        $findings = (new SecretScanner())->scanDirectory($this->dir);

        $this->assertCount(1, $findings);
        $this->assertSame('src/deep/Client.php:2', $findings[0]->location);
    }

    public function test_committed_env_files_and_ssh_keys_are_flagged_by_name(): void
    {
        file_put_contents($this->dir . '/.env', "APP_KEY=base64:abc\n");
        file_put_contents($this->dir . '/id_rsa', "not a real key\n");

        $types = array_map(static fn ($f): string => $f->type, (new SecretScanner())->scanDirectory($this->dir));

        $this->assertSame(['Committed credentials file', 'Committed credentials file'], $types);
    }

    public function test_copies_of_env_files_are_flagged_but_templates_and_encrypted_ones_are_not(): void
    {
        $flagged = ['.env.backup', '.env.bak', '.env.old', '.env.prod', '.env.live', '.env.production.bak', '.env.local.2026-01-01'];
        foreach ([...$flagged, '.env.example', '.env.production.example', '.env.testing', '.env.ci', '.env.dusk.local', '.env.production.encrypted', '.envrc'] as $name) {
            file_put_contents($this->dir . '/' . $name, "APP_NAME=x\n");
        }

        $locations = array_map(static fn ($f): string => $f->location, (new SecretScanner())->scanDirectory($this->dir));
        sort($flagged);
        sort($locations);

        $this->assertSame($flagged, $locations);
    }

    /** @return array<string,string> */
    private function assignments(): array
    {
        return [
            'Laravel application key' => 'APP_KEY=' . 'base64:' . str_repeat('aB3dE6', 7) . 'x=',
            'AWS secret access key' => "'aws_secret_access_key' => '" . str_repeat('aB3/dE6+', 5) . "'",
            'Password in a connection URL' => 'DATABASE_URL="postgres' . '://app:' . 'k3J9xQ2m' . '@db.acme.io:5432/app"',
        ];
    }

    public function test_assignments_in_files_are_detected(): void
    {
        foreach ($this->assignments() as $type => $line) {
            file_put_contents($this->dir . '/notes.txt', "first\n{$line}\n");
            $findings = (new SecretScanner())->scanDirectory($this->dir);

            $this->assertCount(1, $findings, "{$type} was not detected");
            $this->assertSame([$type, 'notes.txt:2'], [$findings[0]->type, $findings[0]->location]);

            file_put_contents($this->dir . '/notes.txt', "{$line} # slipway-scan-ignore\n");
            $this->assertSame([], (new SecretScanner())->scanDirectory($this->dir));
        }
    }

    public function test_throwaway_values_in_files_are_not_flagged(): void
    {
        $key = $this->assignments()['Laravel application key'];
        mkdir($this->dir . '/tests');
        mkdir($this->dir . '/.github');
        foreach (['.env.testing', '.env.example', '.env.dusk.local', 'tests/bootstrap.php', '.github/ci.yml'] as $file) {
            file_put_contents($this->dir . '/' . $file, $key . "\n");
        }

        file_put_contents($this->dir . '/readme.md', implode("\n", [
            'APP_KEY=',
            'APP_KEY=base64:',
            'AWS_SECRET_ACCESS_KEY=' . 'wJalrXUtnFEMI/K7MDENG/' . 'bPxRfiCYEXAMPLEKEY',
            'AWS_SECRET_ACCESS_KEY=${AWS_SECRET_ACCESS_KEY}',
            'mysql://root:password@db.acme.io/app',
            'mysql://root:k3J9xQ2m@127.0.0.1:3306/app',
            'mysql://root:k3J9xQ2m@mysql:3306/app',
            'mysql://user:k3J9xQ2m@db.example.com/app',
            'mysql://user:${DB_PASSWORD}@db.acme.io/app',
            'mysql://user:<password>@db.acme.io/app',
            'mysql://user:your-password@db.acme.io/app',
        ]));

        $this->assertSame([], array_map(strval(...), (new SecretScanner())->scanDirectory($this->dir)));
    }

    public function test_vendor_node_modules_and_git_are_skipped(): void
    {
        foreach (['vendor/pkg', 'node_modules/pkg', '.git/objects', 'storage/logs'] as $d) {
            mkdir($this->dir . '/' . $d, 0775, true);
            file_put_contents($this->dir . '/' . $d . '/x.txt', $this->samples()['GitHub token']);
        }

        $this->assertSame([], (new SecretScanner())->scanDirectory($this->dir));
    }

    public function test_nested_dependency_directories_are_skipped_but_published_vendor_directories_are_not(): void
    {
        foreach (['packages/a/vendor', 'packages/a/node_modules/pkg', 'packages/b/.git/objects'] as $d) {
            mkdir($this->dir . '/' . $d, 0775, true);
            file_put_contents($this->dir . '/' . $d . '/x.txt', $this->samples()['GitHub token']);
        }
        file_put_contents($this->dir . '/packages/a/vendor/autoload.php', '<?php');

        mkdir($this->dir . '/resources/views/vendor', 0775, true);
        file_put_contents($this->dir . '/resources/views/vendor/mail.txt', $this->samples()['GitHub token']);

        $findings = (new SecretScanner())->scanDirectory($this->dir);

        $this->assertCount(1, $findings);
        $this->assertSame('resources/views/vendor/mail.txt:1', $findings[0]->location);
    }

    public function test_ignored_paths_are_skipped(): void
    {
        mkdir($this->dir . '/tests/fixtures', 0775, true);
        file_put_contents($this->dir . '/tests/fixtures/leak.txt', $this->samples()['GitHub token']);

        $this->assertCount(1, (new SecretScanner())->scanDirectory($this->dir));
        $this->assertSame([], (new SecretScanner(['tests/fixtures']))->scanDirectory($this->dir));
    }

    private function initGitRepository(): void
    {
        exec('git -C ' . escapeshellarg($this->dir) . ' init -q 2>&1', $output, $code);

        if ($code !== 0) {
            $this->markTestSkipped('git is not available.');
        }
    }

    public function test_in_a_git_repository_a_gitignored_env_file_is_not_reported(): void
    {
        $this->initGitRepository();
        file_put_contents($this->dir . '/.gitignore', ".env\n");
        file_put_contents($this->dir . '/.env', 'SLACK=' . $this->samples()['Slack webhook URL'] . "\n");

        $this->assertSame([], (new SecretScanner())->scanDirectory($this->dir));
    }

    public function test_in_a_git_repository_an_unignored_env_file_is_flagged_at_any_depth(): void
    {
        $this->initGitRepository();
        mkdir($this->dir . '/services/api', 0775, true);
        file_put_contents($this->dir . '/services/api/.env', "APP_KEY=base64:abc\n");

        $findings = (new SecretScanner())->scanDirectory($this->dir);

        $this->assertCount(1, $findings);
        $this->assertSame('Committed credentials file', $findings[0]->type);
        $this->assertSame('services/api/.env', $findings[0]->location);
    }

    public function test_in_a_git_repository_credentials_in_untracked_files_are_found(): void
    {
        $this->initGitRepository();
        file_put_contents($this->dir . '/notes.md', 'token ' . $this->samples()['GitHub token'] . "\n");

        $findings = (new SecretScanner())->scanDirectory($this->dir);

        $this->assertCount(1, $findings);
        $this->assertSame('notes.md:1', $findings[0]->location);
    }

    private function commitEverything(): void
    {
        exec(
            'git -C ' . escapeshellarg($this->dir) . ' add -A && git -C ' . escapeshellarg($this->dir)
            . ' -c user.name=test -c user.email=test@example.com -c commit.gpgsign=false commit -q -m init 2>&1',
            $output,
            $code,
        );

        if ($code !== 0) {
            $this->markTestSkipped('git cannot commit in this environment.');
        }
    }

    public function test_changed_scan_only_reports_modified_staged_and_untracked_files(): void
    {
        $this->initGitRepository();
        file_put_contents($this->dir . '/old.txt', 'token ' . $this->samples()['GitHub token'] . "\n");
        file_put_contents($this->dir . '/edited.txt', "clean\n");
        file_put_contents($this->dir . '/gone.txt', 'token ' . $this->samples()['AWS access key ID'] . "\n");
        $this->commitEverything();

        file_put_contents($this->dir . '/edited.txt', 'token ' . $this->samples()['Stripe live key'] . "\n");
        file_put_contents($this->dir . '/new.txt', 'token ' . $this->samples()['npm token'] . "\n");
        unlink($this->dir . '/gone.txt');

        $locations = array_map(static fn ($f): string => $f->location, (new SecretScanner())->scanChanged($this->dir));
        sort($locations);

        $this->assertSame(['edited.txt:1', 'new.txt:1'], $locations);
        $this->assertCount(3, (new SecretScanner())->scanDirectory($this->dir), 'a full scan still sees the committed leak');
    }

    public function test_changed_scan_can_compare_against_a_base_ref(): void
    {
        $this->initGitRepository();
        file_put_contents($this->dir . '/old.txt', 'token ' . $this->samples()['GitHub token'] . "\n");
        $this->commitEverything();
        file_put_contents($this->dir . '/branch.txt', 'token ' . $this->samples()['npm token'] . "\n");
        exec('git -C ' . escapeshellarg($this->dir) . ' add -A && git -C ' . escapeshellarg($this->dir) . ' -c user.name=t -c user.email=t@example.com -c commit.gpgsign=false commit -q -m branch 2>&1');

        $this->assertSame([], (new SecretScanner())->scanChanged($this->dir));

        $findings = (new SecretScanner())->scanChanged($this->dir, 'HEAD~1');

        $this->assertCount(1, $findings);
        $this->assertSame('branch.txt:1', $findings[0]->location);
    }

    public function test_changed_scan_works_before_the_first_commit(): void
    {
        $this->initGitRepository();
        file_put_contents($this->dir . '/new.txt', 'token ' . $this->samples()['GitHub token'] . "\n");

        $this->assertCount(1, (new SecretScanner())->scanChanged($this->dir));
    }

    public function test_changed_scan_requires_a_git_repository_and_a_valid_ref(): void
    {
        try {
            (new SecretScanner())->scanChanged($this->dir);
            $this->fail('Expected an exception outside a git repository.');
        } catch (\RuntimeException $exception) {
            $this->assertStringContainsString('git repository', $exception->getMessage());
        }

        $this->initGitRepository();

        foreach (['--output=/tmp/x', 'no-such-ref'] as $ref) {
            try {
                (new SecretScanner())->scanChanged($this->dir, $ref);
                $this->fail("Expected an exception for [{$ref}].");
            } catch (\RuntimeException $exception) {
                $this->assertNotSame('', $exception->getMessage());
            }
        }
    }

    public function test_changed_scan_reads_what_is_staged_even_when_the_file_was_edited_or_removed_since(): void
    {
        $this->initGitRepository();
        file_put_contents($this->dir . '/a.txt', "clean\n");
        file_put_contents($this->dir . '/b.txt', "clean\n");
        $this->commitEverything();

        $git = 'git -C ' . escapeshellarg($this->dir);
        foreach (['a.txt', 'b.txt', '.env'] as $file) {
            file_put_contents($this->dir . '/' . $file, "x\nkey=" . $this->samples()['GitHub token'] . "\n");
        }
        exec("{$git} add -A 2>&1");
        file_put_contents($this->dir . '/a.txt', "clean again\n");
        unlink($this->dir . '/b.txt');
        unlink($this->dir . '/.env');

        $locations = array_map(static fn ($f): string => $f->location, (new SecretScanner())->scanChanged($this->dir));
        sort($locations);

        $this->assertSame(['.env (staged)', '.env (staged):2', 'a.txt (staged):2', 'b.txt (staged):2'], $locations);
    }

    public function test_a_staged_file_that_is_unchanged_on_disk_is_reported_once(): void
    {
        $this->initGitRepository();
        file_put_contents($this->dir . '/a.txt', $this->samples()['GitHub token']);
        exec('git -C ' . escapeshellarg($this->dir) . ' add -A 2>&1');

        $this->assertCount(1, (new SecretScanner())->scanChanged($this->dir));
    }

    public function test_staged_content_respects_ignored_paths(): void
    {
        $this->initGitRepository();
        mkdir($this->dir . '/fixtures');
        file_put_contents($this->dir . '/fixtures/a.txt', $this->samples()['GitHub token']);
        exec('git -C ' . escapeshellarg($this->dir) . ' add -A 2>&1');
        unlink($this->dir . '/fixtures/a.txt');

        $this->assertSame([], (new SecretScanner(['fixtures']))->scanChanged($this->dir));
    }

    public function test_changed_scan_fails_when_git_cannot_read_the_repository(): void
    {
        $this->initGitRepository();
        file_put_contents($this->dir . '/leak.txt', $this->samples()['GitHub token']);

        // What git does in a container whose user does not own the checkout ("dubious ownership"). The git
        // config of the machine is left out, because "safe.directory = *" in it turns the check off.
        $environment = ['GIT_TEST_ASSUME_DIFFERENT_OWNER' => '1', 'GIT_CONFIG_GLOBAL' => '/dev/null', 'GIT_CONFIG_NOSYSTEM' => '1'];
        $previous = array_map(getenv(...), array_combine(array_keys($environment), array_keys($environment)));
        foreach ($environment as $name => $value) {
            putenv("{$name}={$value}");
        }

        try {
            (new SecretScanner())->scanChanged($this->dir);
            $this->fail('Expected the scan to fail instead of passing without reading a file.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('git could not read this repository', $exception->getMessage());
            $this->assertStringContainsString('dubious ownership', $exception->getMessage());
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : "{$name}={$value}");
            }
        }
    }

    public function test_binary_and_oversized_files_are_skipped(): void
    {
        file_put_contents($this->dir . '/image.bin', "\0\0" . $this->samples()['GitHub token']);
        file_put_contents($this->dir . '/huge.txt', str_repeat('a', 1_100_000) . $this->samples()['GitHub token']);

        $this->assertSame([], (new SecretScanner())->scanDirectory($this->dir));
    }

    public function test_text_files_that_are_too_large_to_scan_are_listed(): void
    {
        file_put_contents($this->dir . '/dump.sql', str_repeat("insert\n", 200_000));
        file_put_contents($this->dir . '/data.bin', "\0" . str_repeat('x', 1_200_000));
        file_put_contents($this->dir . '/photo.png', str_repeat('x', 1_200_000));
        file_put_contents($this->dir . '/small.txt', 'ok');

        $scanner = new SecretScanner();
        $scanner->scanDirectory($this->dir);
        $this->assertSame(['dump.sql' => 'larger than 1 MB'], $scanner->unscannedFiles());

        unlink($this->dir . '/dump.sql');
        $scanner->scanDirectory($this->dir);
        $this->assertSame([], $scanner->unscannedFiles(), 'every scan starts with an empty list');
    }

    public function test_a_staged_file_that_is_too_large_to_scan_is_listed(): void
    {
        $this->initGitRepository();
        file_put_contents($this->dir . '/dump.sql', str_repeat("insert\n", 200_000));
        exec('git -C ' . escapeshellarg($this->dir) . ' add -A 2>&1');
        file_put_contents($this->dir . '/dump.sql', 'ok');

        $scanner = new SecretScanner();
        $scanner->scanChanged($this->dir);

        $this->assertSame(['dump.sql (staged)' => 'larger than 1 MB'], $scanner->unscannedFiles());
    }

    public function test_symlinks_are_not_followed(): void
    {
        $outside = Fixture::tempDir();
        file_put_contents($outside . '/leak.txt', $this->samples()['GitHub token']);
        symlink($outside, $this->dir . '/link');

        try {
            $this->assertSame([], (new SecretScanner())->scanDirectory($this->dir));
        } finally {
            Fixture::remove($outside);
        }
    }
}
