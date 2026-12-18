<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Model;

final class CacheDef
{
    /** Dependency caches: keyed on lockfile hashes. */
    public const string FILES = 'files';

    /**
     * Result caches (PHPStan, Pint, Pest, extra paths): saved for every commit and restored from
     * the newest earlier save, because their contents change on every run.
     */
    public const string COMMIT = 'commit';

    /**
     * @param list<string> $paths
     * @param list<string> $keyFiles Files whose hash keys the cache (e.g. composer.lock). Unused for COMMIT caches.
     * @param self::FILES|self::COMMIT $strategy
     */
    public function __construct(
        public readonly string $name,
        public readonly array $paths,
        public readonly array $keyFiles,
        public readonly string $strategy = self::FILES,
    ) {
    }

    /** @param list<string> $paths */
    public static function results(string $name, array $paths): self
    {
        return new self($name, $paths, [], self::COMMIT);
    }

    public function isPerCommit(): bool
    {
        return $this->strategy === self::COMMIT;
    }
}
