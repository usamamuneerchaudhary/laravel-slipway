<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Console;

use Usamamuneerchaudhary\Slipway\Compiler;
use Usamamuneerchaudhary\Slipway\Support\Actionlint;

/** The drift guard. Runs in CI so a hand-edited or stale pipeline file fails the build. */
final class CheckCommand extends SlipwayCommand
{
    protected $signature = 'slipway:check
        {--config= : Path to a configuration file (default: config/slipway.php)}
        {--no-actionlint : Do not run actionlint on the GitHub workflows even when it is installed}';

    protected $description = 'Fail if the committed pipeline files differ from what the configuration compiles to';

    public function handle(Compiler $compiler, Actionlint $actionlint): int
    {
        $located = $this->locate();
        if ($located === null) {
            return self::FAILURE;
        }

        $result = $this->compile($compiler, $located, false);
        if ($result === null) {
            return self::FAILURE;
        }

        $drift = $compiler->drift($result, $located['root']);
        $linted = $this->option('no-actionlint') ? true : $this->actionlint($actionlint, $result->files);

        if ($drift === []) {
            $this->info('Pipeline files are up to date with ' . $located['source'] . '.');

            return $linted ? self::SUCCESS : self::FAILURE;
        }

        foreach ($drift as $path => $state) {
            $this->error(sprintf('%s is %s.', $path, $state === 'missing' ? 'missing' : 'out of date (edited by hand, or the config changed)'));
        }
        $this->line('Run "' . ($located['config']['artisan'] ?? 'php artisan') . ' slipway:compile" and commit the result.');

        return self::FAILURE;
    }

    /**
     * Lint the generated GitHub workflows (as compiled, not as committed) with actionlint, if installed.
     *
     * @param array<string,\Usamamuneerchaudhary\Slipway\GeneratedFile> $files
     */
    private function actionlint(Actionlint $actionlint, array $files): bool
    {
        $workflows = array_filter($files, static fn ($file): bool => str_starts_with($file->path, '.github/workflows/'));
        if ($workflows === [] || ! $actionlint->available()) {
            return true;
        }

        $ok = true;
        foreach ($workflows as $file) {
            $problems = $actionlint->lint($file->contents, $file->path);
            if ($problems === []) {
                $this->line('actionlint: ' . $file->path . ' is valid.');
                continue;
            }

            $ok = false;
            $this->error('actionlint found problems in ' . $file->path . ':');
            foreach ($problems as $problem) {
                $this->line('  ' . $problem);
            }
        }

        return $ok;
    }
}
