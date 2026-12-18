<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Support;

/**
 * Runs rhysd/actionlint on generated GitHub workflows when it is installed. Shellcheck and pyflakes
 * integration is turned off: the point is the workflow's structure and expressions, not the style of
 * the shell scripts inside it.
 *
 * @phpstan-type RunResult array{exit: int, stdout: string, stderr: string}
 */
final class Actionlint
{
    /** @var callable(list<string>, string): RunResult */
    private $run;

    /**
     * @param (callable(list<string> $args, string $stdin): RunResult)|null $run
     */
    public function __construct(?callable $run = null)
    {
        $this->run = $run ?? [$this, 'runActionlint'];
    }

    public function available(): bool
    {
        return ($this->run)(['-version'], '')['exit'] === 0;
    }

    /**
     * @return list<string> One line per problem, "path:line:column: message [rule]".
     */
    public function lint(string $yaml, string $path): array
    {
        $result = ($this->run)(['-no-color', '-oneline', '-shellcheck=', '-pyflakes=', '-stdin-filename', $path, '-'], $yaml);

        if ($result['exit'] === 0) {
            return [];
        }

        $problems = array_values(array_filter(
            array_map('trim', preg_split('/\R/', $result['stdout']) ?: []),
            static fn (string $line): bool => $line !== ''
        ));

        if ($result['exit'] === 1 && $problems !== []) {
            return $problems;
        }

        return ['actionlint could not check ' . $path . ': ' . trim($result['stderr'] !== '' ? $result['stderr'] : $result['stdout'])];
    }

    /**
     * @param list<string> $args
     * @return RunResult
     */
    public function runActionlint(array $args, string $stdin): array
    {
        if (! $this->onPath('actionlint') && ! $this->onPath('actionlint.exe')) {
            return ['exit' => 127, 'stdout' => '', 'stderr' => 'actionlint not found'];
        }

        $process = @proc_open(
            array_merge(['actionlint'], $args),
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            null,
            ['PATH' => (string) getenv('PATH'), 'HOME' => (string) getenv('HOME')],
        );

        if (! is_resource($process)) {
            return ['exit' => 127, 'stdout' => '', 'stderr' => 'actionlint could not be started'];
        }

        fwrite($pipes[0], $stdin);
        fclose($pipes[0]);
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
