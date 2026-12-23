<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Local;

use InvalidArgumentException;
use Usamamuneerchaudhary\Slipway\Model\Pipeline;
use Usamamuneerchaudhary\Slipway\Model\StepType;

/**
 * The commands in one stage that can run on this machine: no services, deploys, artifacts, or secrets,
 * and nothing that would change the developer's own .env or remove their dev dependencies.
 *
 * @phpstan-type PlannedCommand array{job: string, name: string, command: string, timeout: int, env: array<string,string>}
 */
final class LocalStagePlan
{
    /**
     * @param  list<PlannedCommand>  $commands
     * @param  list<string>  $skips
     * @param  list<string>  $notes
     */
    public function __construct(
        public readonly string $stage,
        public readonly array $commands,
        public readonly array $skips,
        public readonly array $notes,
    ) {
    }

    public static function for(Pipeline $pipeline, string $stage): self
    {
        $stages = $pipeline->stages();
        if (! isset($stages[$stage])) {
            throw new InvalidArgumentException(
                "Unknown stage [{$stage}]. Available: " . implode(', ', array_keys($stages)) . '.'
            );
        }

        $commands = [];
        $skips = [];
        $notes = [];

        foreach ($stages[$stage] as $job) {
            if ($job->id === 'slipway-guard' || $job->gate) {
                continue;
            }

            if ($job->environment !== null) {
                $skips[] = "Skipped job [{$job->id}]: it is a deploy. Run it with slipway:test-pipeline --include-deploy.";

                continue;
            }

            if ($job->services !== []) {
                $skips[] = "Skipped job [{$job->id}]: it uses services. Run it with slipway:test-pipeline.";

                continue;
            }

            if ($job->artifactPaths !== []) {
                $skips[] = "Skipped job [{$job->id}]: artifact steps only run in CI, and it installs Composer packages without dev dependencies.";

                continue;
            }

            if ($job->isMatrix()) {
                $notes[] = "Job [{$job->id}] is a PHP matrix in CI. This local run uses the PHP on PATH once.";
            }

            if ($job->isSharded()) {
                $notes[] = "Job [{$job->id}] runs in {$job->shards} shards in CI. This local run is shard 1 of 1, the whole suite.";
            }

            $ran = 0;
            foreach ($job->steps as $step) {
                if ($step->type !== StepType::Run) {
                    $skips[] = "Skipped step [{$step->name}] in [{$job->id}]: artifact steps only run in CI.";

                    continue;
                }

                if ($step->secrets !== []) {
                    $skips[] = "Skipped step [{$step->name}] in [{$job->id}]: it reads a secret.";

                    continue;
                }

                if ($step->runOn === 'failure') {
                    $skips[] = "Skipped step [{$step->name}] in [{$job->id}]: it only runs when a previous step fails.";

                    continue;
                }

                if ($step->run === null || $step->run === '') {
                    continue;
                }

                if (str_contains($step->run, 'key:generate')) {
                    $skips[] = "Skipped step [{$step->name}] in [{$job->id}]: it would replace the APP_KEY in your .env.";

                    continue;
                }

                if (str_contains($step->run, '${{')) {
                    $skips[] = "Skipped step [{$step->name}] in [{$job->id}]: it uses a \${{ }} expression, which only GitHub Actions evaluates.";

                    continue;
                }

                $commands[] = [
                    'job' => $job->id,
                    'name' => $step->name,
                    'command' => $step->run,
                    'timeout' => $job->timeoutMinutes * 60,
                    'env' => array_filter(array_merge($job->env, $step->env), static fn (string $value): bool => ! str_contains($value, '${{')),
                ];
                $ran++;
            }

            if ($ran === 0) {
                $skips[] = "Skipped job [{$job->id}]: it has no local-safe steps.";
            }
        }

        return new self($stage, $commands, array_values(array_unique($skips)), array_values(array_unique($notes)));
    }

    /** @return list<string> */
    public static function runnableStages(Pipeline $pipeline): array
    {
        $names = [];
        foreach (array_keys($pipeline->stages()) as $stage) {
            if (self::for($pipeline, $stage)->commands !== []) {
                $names[] = $stage;
            }
        }

        return $names;
    }
}
