<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Console;

use InvalidArgumentException;
use Symfony\Component\Process\Process;
use Usamamuneerchaudhary\Slipway\Compiler;
use Usamamuneerchaudhary\Slipway\Local\LocalStagePlan;

final class RunCommand extends SlipwayCommand
{
    protected $signature = 'slipway:run
        {stage? : Stage to run (default: quality when that stage has local-safe steps)}
        {--config= : Path to a configuration file (default: config/slipway.php)}';

    protected $description = 'Run a local-safe pipeline stage on this machine (no services, deploys, or secrets)';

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

        $stages = array_keys($result->pipeline->stages());
        $runnable = LocalStagePlan::runnableStages($result->pipeline);
        $requested = $this->argument('stage');
        $requested = is_string($requested) && $requested !== '' ? $requested : null;

        $stage = $this->resolveStage($requested, $stages, $runnable);
        if ($stage === null) {
            return self::FAILURE;
        }

        try {
            $plan = LocalStagePlan::for($result->pipeline, $stage);
        } catch (InvalidArgumentException $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }

        foreach ($plan->notes as $note) {
            $this->warn($note);
        }
        foreach ($plan->skips as $skip) {
            $this->warn($skip);
        }

        if ($plan->commands === []) {
            $this->error("Nothing to run in stage [{$stage}]. Jobs that need services or deploy should use slipway:test-pipeline.");

            return self::FAILURE;
        }

        foreach ($plan->commands as $command) {
            $this->newLine();
            $this->info($command['job'] . ': ' . $command['name']);
            $this->line('$ ' . $command['command']);

            // A sharded job runs whole locally: shard 1 of 1.
            $env = ['SLIPWAY_SHARD' => '1', 'SLIPWAY_SHARD_TOTAL' => '1'] + $command['env'];
            // Stop at the first failing line, as the providers do.
            $process = Process::fromShellCommandline("set -e\n" . $command['command'], $located['root'], $env, null, $command['timeout']);
            $process->run(function (string $type, string $buffer): void {
                $this->output->write($buffer);
            });

            $exit = $process->getExitCode() ?? 1;
            if ($exit !== 0) {
                $this->error("Command failed with exit code {$exit}.");

                return self::FAILURE;
            }
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $stages
     * @param  list<string>  $runnable
     */
    private function resolveStage(?string $requested, array $stages, array $runnable): ?string
    {
        if ($requested !== null) {
            if (! in_array($requested, $stages, true)) {
                $this->error("Unknown stage [{$requested}]. Available: " . implode(', ', $stages) . '.');

                return null;
            }

            return $requested;
        }

        if (in_array('quality', $runnable, true)) {
            return 'quality';
        }

        if ($this->input->isInteractive() && $runnable !== []) {
            $chosen = $this->choice('Which stage should run?', $runnable, $runnable[0]);

            return is_string($chosen) ? $chosen : $runnable[0];
        }

        $this->error('Pass a stage name (available: ' . implode(', ', $stages) . ').');

        return null;
    }
}
