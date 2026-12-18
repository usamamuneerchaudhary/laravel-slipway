<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Console;

use Usamamuneerchaudhary\Slipway\Compiler;
use Usamamuneerchaudhary\Slipway\Support\GitHubDoctor;

final class DoctorCommand extends SlipwayCommand
{
    protected $signature = 'slipway:doctor
        {--config= : Path to a configuration file (default: config/slipway.php)}';

    protected $description = 'Verify GitHub secret and environment names exist, without printing values';

    public function handle(Compiler $compiler, GitHubDoctor $doctor): int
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
            $this->error('The GitHub driver is not enabled, so there is nothing to check on GitHub.');

            return self::FAILURE;
        }

        $report = $doctor->diagnose($result->pipeline);
        foreach ($report['lines'] as $line) {
            $this->line($line);
        }

        return $report['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
