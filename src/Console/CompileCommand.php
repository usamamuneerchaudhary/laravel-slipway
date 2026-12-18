<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Console;

use Usamamuneerchaudhary\Slipway\Compiler;
use Usamamuneerchaudhary\Slipway\CompileResult;

final class CompileCommand extends SlipwayCommand
{
    protected $signature = 'slipway:compile
        {--config= : Path to a configuration file (default: config/slipway.php)}
        {--dry-run : Show which files would change without writing them}';

    protected $description = 'Compile the Slipway configuration into pipeline files for every enabled provider';

    public function handle(Compiler $compiler): int
    {
        $located = $this->locate();
        if ($located === null) {
            return self::FAILURE;
        }

        $result = $this->compile($compiler, $located);
        if ($result === null) {
            return self::FAILURE;
        }

        $renamed = $compiler->checkNameChanges($result, $located['root']);

        if ($this->option('dry-run')) {
            $drift = $compiler->drift($result, $located['root']);
            if ($drift === []) {
                $this->info('Nothing to change: pipeline files are up to date.');
            }
            foreach ($drift as $path => $state) {
                $this->line(sprintf('  would %s %s', $state === 'missing' ? 'create' : 'update', $path));
            }

            $this->reportRenamedChecks($renamed, $result);
            $this->reportOmitted($result);

            return self::SUCCESS;
        }

        $changed = $compiler->write($result, $located['root']);

        foreach ($result->files as $file) {
            $this->line(sprintf('  %s %s', in_array($file->path, $changed, true) ? 'wrote    ' : 'unchanged', $file->path));
        }

        $this->info($changed === [] ? 'Pipeline files already up to date.' : 'Compiled ' . count($changed) . ' pipeline file(s). Commit them with your config.');

        $this->reportRenamedChecks($renamed, $result);
        $this->reportOmitted($result);

        return self::SUCCESS;
    }

    /** @param array{removed:list<string>,added:list<string>}|null $renamed */
    private function reportRenamedChecks(?array $renamed, CompileResult $result): void
    {
        if ($renamed === null) {
            return;
        }

        $this->newLine();
        $this->warn('GitHub check names changed. Branch protection that requires the old names will wait for checks that never run.');
        $this->line('  Update the required status checks (Settings > Branches, or Rules > Rulesets):');
        foreach ($renamed['removed'] as $name) {
            $this->line('    - ' . $name);
        }
        foreach ($renamed['added'] as $name) {
            $this->line('    + ' . $name);
        }

        $gate = null;
        foreach ($result->pipeline->jobs as $job) {
            $job->gate && $gate = $job->name;
        }
        $this->line($gate !== null
            ? "  Require only \"{$gate}\" and renames stop mattering."
            : "  Add 'gate' => 'CI passed' to the config and require only that check, so renames stop mattering.");
    }

    /** Features left out with strict => false, boxed so a missing job cannot go unnoticed. */
    private function reportOmitted(CompileResult $result): void
    {
        if ($result->omitted === []) {
            return;
        }

        $lines = ['LEFT OUT because strict => false:'];
        foreach ($result->omitted as $driver => $features) {
            foreach ($features as $feature) {
                $lines[] = "  {$driver}: {$feature}";
            }
        }
        $lines[] = "Set 'strict' => true to make these errors.";

        $width = max(array_map('mb_strwidth', $lines));
        $this->newLine();
        $this->warn('+' . str_repeat('-', $width + 2) . '+');
        foreach ($lines as $line) {
            $this->warn('| ' . $line . str_repeat(' ', $width - mb_strwidth($line)) . ' |');
        }
        $this->warn('+' . str_repeat('-', $width + 2) . '+');
    }
}
