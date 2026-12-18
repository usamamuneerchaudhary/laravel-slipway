<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Model;

/**
 * A backing service (database, cache) started alongside a job.
 *
 * `$env` is the container's own configuration. `$appEnv` is a function of the host
 * name (which differs per provider) producing the env vars the Laravel app needs.
 */
final class Service
{
    /**
     * @param array<string,string> $env       Container environment.
     * @param list<int>            $ports
     * @param array<string,string> $appEnv    App env; the literal "{host}" is replaced per driver.
     * @param string|null          $dataDir   Where the service keeps its data (mounted as tmpfs when $tmpfs).
     * @param bool                 $tmpfs     Keep the data directory in memory. Only GitHub Actions and local runs can.
     */
    public function __construct(
        public readonly string $name,
        public readonly string $image,
        public readonly array $env = [],
        public readonly array $ports = [],
        public readonly array $appEnv = [],
        public readonly ?string $healthCmd = null,
        public readonly ?string $dataDir = null,
        public readonly bool $tmpfs = false,
    ) {
    }

    /**
     * Copy with some constructor properties replaced.
     *
     * @param array<string,mixed> $changes
     */
    public function with(array $changes): self
    {
        return new self(...array_merge(get_object_vars($this), $changes));
    }
}
