<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Support;

use RuntimeException;
use Usamamuneerchaudhary\Slipway\Model\Pipeline;

/**
 * Checks that secret and environment NAMES declared in the pipeline exist on GitHub.
 * Values are never read or printed.
 *
 * @phpstan-type GhResult array{exit: int, stdout: string, stderr: string}
 */
final class GitHubDoctor
{
    /** @var callable(list<string>): GhResult */
    private $run;

    /**
     * @param  (callable(list<string> $args): GhResult)|null  $run
     */
    public function __construct(?callable $run = null)
    {
        $this->run = $run ?? [$this, 'runGh'];
    }

    /**
     * @return array{ok: bool, lines: list<string>}
     */
    public function diagnose(Pipeline $pipeline): array
    {
        $auth = ($this->run)(['auth', 'status']);
        if ($auth['exit'] !== 0) {
            return [
                'ok' => false,
                'lines' => ['gh is missing or not authenticated. Install the GitHub CLI and run gh auth login.'],
            ];
        }

        $repoView = ($this->run)(['repo', 'view', '--json', 'nameWithOwner', '--jq', '.nameWithOwner']);
        $repo = trim($repoView['stdout']);
        if ($repoView['exit'] !== 0 || preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#D', $repo) !== 1) {
            return [
                'ok' => false,
                'lines' => ['Could not resolve the GitHub repository. Run this command inside a GitHub checkout.'],
            ];
        }

        $unread = [];
        $names = function (array $args, string $what) use (&$unread): array {
            $result = ($this->run)($args);
            if ($result['exit'] !== 0) {
                $unread[] = "gh could not list {$what}. Your login may lack access to them.";
            }

            return $this->nameLines($result);
        };

        $present = [];
        foreach ($names(['secret', 'list', '--json', 'name', '--jq', '.[].name'], 'the repository secrets') as $name) {
            $present[$name] = true;
        }

        $remoteEnvironments = [];
        foreach ($names(['api', 'repos/' . $repo . '/environments', '--jq', '.environments[].name'], 'the environments') as $name) {
            $remoteEnvironments[$name] = true;
        }

        $lines = ['Repository: ' . $repo];
        $ok = true;

        // A list that could not be read says nothing about which names exist.
        if ($unread !== []) {
            return ['ok' => false, 'lines' => [...$lines, ...$unread]];
        }

        foreach (array_keys($pipeline->environments) as $environment) {
            if (! isset($remoteEnvironments[$environment])) {
                $lines[] = "Environment [{$environment}] is missing.";
                $ok = false;

                continue;
            }

            $lines[] = "Environment [{$environment}] exists.";
            foreach ($names(['secret', 'list', '--env', $environment, '--json', 'name', '--jq', '.[].name'], "the secrets of environment [{$environment}]") as $name) {
                $present[$name] = true;
            }
        }

        if ($pipeline->declaredSecrets === [] && $pipeline->environments === []) {
            $lines[] = 'No secrets or environments declared.';

            return ['ok' => true, 'lines' => $lines];
        }

        if ($unread !== []) {
            return ['ok' => false, 'lines' => [...$lines, ...$unread]];
        }

        foreach ($pipeline->declaredSecrets as $secret) {
            if (isset($present[$secret])) {
                $lines[] = "Secret [{$secret}] is present.";
            } else {
                $lines[] = "Secret [{$secret}] is missing from the repository and every environment.";
                $ok = false;
            }
        }

        return ['ok' => $ok, 'lines' => $lines];
    }

    /**
     * @param  GhResult  $result
     * @return list<string>
     */
    private function nameLines(array $result): array
    {
        if ($result['exit'] !== 0) {
            return [];
        }

        $names = [];
        foreach (preg_split('/\R/', $result['stdout']) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '' && preg_match('/^[A-Za-z0-9_.-]+$/D', $line) === 1) {
                $names[] = $line;
            }
        }

        return $names;
    }

    /**
     * @param  list<string>  $args
     * @return GhResult
     */
    public function runGh(array $args): array
    {
        if (! $this->onPath('gh') && ! $this->onPath('gh.exe')) {
            return ['exit' => 127, 'stdout' => '', 'stderr' => 'gh not found'];
        }

        $process = @proc_open(
            array_merge(['gh'], $args),
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            array_filter([
                'PATH' => getenv('PATH'),
                'HOME' => getenv('HOME'),
                'XDG_CONFIG_HOME' => getenv('XDG_CONFIG_HOME'),
                'GH_CONFIG_DIR' => getenv('GH_CONFIG_DIR'),
                'GH_HOST' => getenv('GH_HOST'),
                'GH_TOKEN' => getenv('GH_TOKEN'),
                'GITHUB_TOKEN' => getenv('GITHUB_TOKEN'),
                'GH_PROMPT_DISABLED' => '1',
                'GH_NO_UPDATE_NOTIFIER' => '1',
            ], is_string(...)),
        );

        if (! is_resource($process)) {
            throw new RuntimeException('gh is required to check GitHub secrets and environments.');
        }

        $stdout = (string) stream_get_contents($pipes[1]);
        $stderr = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['exit' => proc_close($process), 'stdout' => $stdout, 'stderr' => $stderr];
    }

    private function onPath(string $binary): bool
    {
        $path = getenv('PATH');
        if (! is_string($path) || $path === '') {
            return false;
        }

        foreach (explode(PATH_SEPARATOR, $path) as $dir) {
            $file = rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . $binary;
            if (is_file($file) && is_executable($file)) {
                return true;
            }
        }

        return false;
    }
}
