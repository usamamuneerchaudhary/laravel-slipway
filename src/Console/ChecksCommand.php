<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Console;

use Usamamuneerchaudhary\Slipway\Compiler;
use Usamamuneerchaudhary\Slipway\Support\RequiredChecks;

final class ChecksCommand extends SlipwayCommand
{
    protected $signature = 'slipway:checks
        {--config= : Path to a configuration file (default: config/slipway.php)}';

    protected $description = 'Print the GitHub status-check names branch protection should require';

    public function handle(Compiler $compiler): int
    {
        $located = $this->locate();
        if ($located === null) {
            return self::FAILURE;
        }

        $result = $this->compile($compiler, $located, false);
        if ($result === null) {
            return self::FAILURE;
        }

        if (! isset($result->files['github'])) {
            $this->error('The GitHub driver is not enabled, so there are no GitHub status checks.');

            return self::FAILURE;
        }

        $this->line('Require these GitHub status checks:');
        foreach (RequiredChecks::github($result->pipeline) as $name) {
            $this->line('  ' . $name);
        }

        return self::SUCCESS;
    }
}
