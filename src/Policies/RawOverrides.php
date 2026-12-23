<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Policies;

/**
 * The `raw` overrides that can undo what a policy guarantees. Policies read the pipeline before `raw` is
 * merged into the YAML, so a check that `raw` skips or a job it reorders still looks correct to them.
 */
final class RawOverrides
{
    private const array GITHUB_JOB_KEYS = ['needs', 'if', 'environment', 'steps', 'continue-on-error', 'uses'];

    private const array GITLAB_JOB_KEYS = ['needs', 'rules', 'when', 'environment', 'script', 'stage', 'allow_failure', 'only', 'except', 'extends', 'trigger'];

    /**
     * @param  array<mixed>  $raw
     * @param  list<string>  $jobs  Ids of the generated jobs.
     * @return list<string> Paths inside `raw`, e.g. "jobs.test.if".
     */
    public static function unseen(string $driver, array $raw, array $jobs): array
    {
        return match ($driver) {
            'github' => self::jobKeys($raw['jobs'] ?? null, $jobs, self::GITHUB_JOB_KEYS, 'jobs.'),
            'gitlab' => [...self::keys($raw, ['stages', 'workflow']), ...self::jobKeys($raw, $jobs, self::GITLAB_JOB_KEYS)],
            'bitbucket' => self::children($raw, 'pipelines'),
            'circleci' => [...self::children($raw, 'workflows'), ...self::jobKeys($raw['jobs'] ?? null, $jobs, ['steps'], 'jobs.')],
            default => [],
        };
    }

    /**
     * @param  list<string>  $jobs
     * @param  list<string>  $keys
     * @return list<string>
     */
    private static function jobKeys(mixed $overrides, array $jobs, array $keys, string $prefix = ''): array
    {
        $found = [];
        foreach (is_array($overrides) ? $overrides : [] as $id => $override) {
            if (! in_array((string) $id, $jobs, true)) {
                continue;
            }

            // Anything but a map replaces or removes the whole job.
            array_push($found, ...(is_array($override) ? self::keys($override, $keys, "{$prefix}{$id}.") : ["{$prefix}{$id}"]));
        }

        return $found;
    }

    /**
     * @param  array<mixed>  $map
     * @param  list<string>  $keys
     * @return list<string>
     */
    private static function keys(array $map, array $keys, string $prefix = ''): array
    {
        return array_values(array_map(static fn (string $key): string => $prefix . $key, array_intersect(array_map('strval', array_keys($map)), $keys)));
    }

    /**
     * @param  array<mixed>  $raw
     * @return list<string>
     */
    private static function children(array $raw, string $key): array
    {
        if (! array_key_exists($key, $raw)) {
            return [];
        }

        return is_array($raw[$key]) ? array_map(static fn (int|string $child): string => "{$key}.{$child}", array_keys($raw[$key])) : [$key];
    }
}
