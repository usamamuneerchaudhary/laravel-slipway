<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Policies;

use Usamamuneerchaudhary\Slipway\Contracts\Policy;
use Usamamuneerchaudhary\Slipway\Model\Job;
use Usamamuneerchaudhary\Slipway\Model\Pipeline;

abstract class AbstractPolicy implements Policy
{
    /**
     * Environments a policy applies to. Defaults to ["production"].
     *
     * @param array<string,mixed> $options
     * @return list<string>
     */
    protected function targets(array $options): array
    {
        $names = $options['environments'] ?? ['production'];

        return is_array($names) ? array_values(array_filter($names, 'is_string')) : ['production'];
    }

    /**
     * Every job that must finish before $job can start (transitive `needs`). A job limited with "on"
     * can be in this list and still be missing from some of $job's runs: use gap() to require a check.
     *
     * @return list<Job>
     */
    protected function ancestors(Pipeline $pipeline, Job $job): array
    {
        return $pipeline->ancestors($job);
    }

    /**
     * @param list<Job> $jobs
     */
    protected function anyStepMatches(array $jobs, string $regex): bool
    {
        foreach ($jobs as $job) {
            foreach ($job->steps as $step) {
                if ($step->run !== null && preg_match($regex, $step->run) === 1) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * Whether $job can start in a run where no earlier job runs a command matching $regex. A stage
     * limited to pull requests or a schedule does not protect a deploy that starts on a push.
     *
     * @return string|null Null when every run is covered, else a hint about why it is not ("" when
     *                     no stage runs the command at all).
     */
    protected function gap(Pipeline $pipeline, Job $job, string $regex): ?string
    {
        $checks = array_filter($this->ancestors($pipeline, $job), fn (Job $earlier): bool => $this->anyStepMatches([$earlier], $regex));

        $uncovered = [];
        foreach ($job->runs() as $run) {
            foreach ($checks as $check) {
                if ($check->takesPartIn($run)) {
                    continue 2;
                }
            }
            $uncovered[] = $run['event'];
        }

        if ($uncovered === []) {
            return null;
        }

        $hints = [];
        foreach ($pipeline->jobs as $other) {
            if ($other->environment === null && $this->anyStepMatches([$other], $regex)) {
                $hints[] = "stage [{$other->stage}] runs on " . implode(', ', $other->events);
            }
        }

        return $hints === [] ? '' : ' ' . ucfirst(implode(' and ', array_unique($hints)))
            . ", but [{$job->environment}] deploys on " . implode(', ', array_unique($uncovered)) . '.';
    }

    /** @return list<Job> Deploy jobs for the targeted environments. */
    protected function deployJobs(Pipeline $pipeline, array $options): array
    {
        $out = [];
        foreach ($this->targets($options) as $name) {
            foreach ($pipeline->jobs as $job) {
                if ($job->environment === $name) {
                    $out[] = $job;
                }
            }
        }

        return $out;
    }
}
