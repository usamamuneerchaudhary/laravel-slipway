<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Model;

/**
 * A unit of execution. Jobs belong to a stage; stages run sequentially and the
 * jobs inside one stage run in parallel.
 */
final class Job
{
    /**
     * @param list<string>          $needs         Job ids that must finish first.
     * @param list<string>          $phpVersions   Empty = this job needs no PHP runtime.
     * @param string|null           $bun           Exact Bun version when a step needs Bun.
     * @param list<string>          $extensions
     * @param list<string>          $tools         CLI tools needed on shell-only jobs (curl, ssh, rsync, git).
     * @param list<Service>         $services
     * @param list<CacheDef>        $caches
     * @param list<Step>            $steps
     * @param list<string>          $events        pull_request|push|tag|schedule|manual
     * @param list<string>|null     $branches      Push branch filter; null = all configured push branches.
     * @param list<string>|null     $tags          Tag pattern filter; null = all configured tag patterns.
     * @param list<string>          $artifactPaths Paths this job publishes as the build artifact.
     * @param array<string,string>  $env
     * @param array<string,string|list<string>> $runner Driver name => runner for this job
     *                                                  (GitHub runs-on, GitLab tags, CircleCI resource class, Bitbucket size).
     * @param int                   $shards        Number of test shards; 1 = not sharded. Commands read
     *                                             $SLIPWAY_SHARD (1-based) and $SLIPWAY_SHARD_TOTAL.
     * @param bool                  $fullHistory   Check out the full git history and expose $SLIPWAY_BASE_REF
     *                                             (the pull request's target branch) for diff-only steps.
     * @param bool                  $gate          The aggregate job that fails when any CI job failed.
     */
    public function __construct(
        public readonly string $id,
        public readonly string $name,
        public readonly string $stage,
        public readonly array $needs = [],
        public readonly array $phpVersions = [],
        public readonly array $extensions = [],
        public readonly ?string $coverage = null,
        public readonly ?string $node = null,
        public readonly ?string $bun = null,
        public readonly array $tools = [],
        public readonly array $services = [],
        public readonly array $caches = [],
        public readonly array $steps = [],
        public readonly int $timeoutMinutes = 20,
        public readonly ?string $environment = null,
        public readonly bool $manual = false,
        public readonly array $events = ['pull_request', 'push'],
        public readonly ?array $branches = null,
        public readonly ?array $tags = null,
        public readonly array $artifactPaths = [],
        public readonly bool $consumesArtifact = false,
        public readonly array $env = [],
        public readonly array $runner = [],
        public readonly int $shards = 1,
        public readonly bool $fullHistory = false,
        public readonly bool $gate = false,
    ) {
    }

    public function isMatrix(): bool
    {
        return count($this->phpVersions) > 1;
    }

    public function isSharded(): bool
    {
        return $this->shards > 1;
    }

    /** @return list<int> 1-based shard numbers */
    public function shardNumbers(): array
    {
        return range(1, max(1, $this->shards));
    }

    public function needsPhp(): bool
    {
        return $this->phpVersions !== [];
    }

    /**
     * The separate kinds of run this job takes part in: one per event, and one per branch or tag
     * filter where it has them.
     *
     * @return list<array{event:string,filter:?string}> A null filter means every configured branch or tag.
     */
    public function runs(): array
    {
        $runs = [];
        foreach ($this->events as $event) {
            foreach ($this->filtersFor($event) ?? [null] as $filter) {
                $runs[] = ['event' => $event, 'filter' => $filter];
            }
        }

        return $runs;
    }

    /**
     * Whether this job always runs in the given kind of run.
     *
     * @param array{event:string,filter:?string} $run
     */
    public function takesPartIn(array $run): bool
    {
        if (! in_array($run['event'], $this->events, true)) {
            return false;
        }

        $filters = $this->filtersFor($run['event']);

        return $filters === null || ($run['filter'] !== null && Pipeline::matchesAny($run['filter'], $filters));
    }

    /** Whether this job runs every time $other does. */
    public function runsWhenever(self $other): bool
    {
        foreach ($other->runs() as $run) {
            if (! $this->takesPartIn($run)) {
                return false;
            }
        }

        return true;
    }

    /** Whether one pipeline run can contain both jobs. */
    public function canRunWith(self $other): bool
    {
        foreach ($other->runs() as $theirs) {
            foreach ($this->runs() as $ours) {
                if ($ours['event'] === $theirs['event'] && (
                    $ours['filter'] === null
                    || $theirs['filter'] === null
                    || Pipeline::matchesAny($ours['filter'], [$theirs['filter']])
                    || Pipeline::matchesAny($theirs['filter'], [$ours['filter']])
                )) {
                    return true;
                }
            }
        }

        return false;
    }

    /** @return list<string>|null */
    private function filtersFor(string $event): ?array
    {
        return match ($event) {
            'push' => $this->branches,
            'tag' => $this->tags,
            default => null,
        };
    }

    /**
     * Copy of this job with some constructor properties replaced.
     *
     * @param array<string,mixed> $changes property name => new value
     */
    public function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }

    /** @return list<string> All secret names referenced by this job's steps. */
    public function secretNames(): array
    {
        $names = [];
        foreach ($this->steps as $step) {
            foreach ($step->secrets as $secret) {
                $names[$secret] = true;
            }
        }

        return array_keys($names);
    }
}
