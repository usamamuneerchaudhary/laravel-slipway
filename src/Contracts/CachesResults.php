<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Contracts;

/**
 * PUBLIC API. A step whose tool keeps a result cache between runs (PHPStan, Pint, Pest).
 *
 * The compiler calls withResultCache(true) before contribute() when `cache.tools` is on (the
 * default). The step then adds the cache flags to its command and declares the directories through
 * Contribution::withCache(CacheDef::results(...)). A step used on its own has the cache off.
 */
interface CachesResults
{
    /** A copy of this step with its result cache turned on or off. */
    public function withResultCache(bool $enabled): static;
}
