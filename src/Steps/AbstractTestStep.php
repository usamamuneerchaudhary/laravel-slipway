<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Steps;

use InvalidArgumentException;
use Usamamuneerchaudhary\Slipway\Contracts\CachesResults;
use Usamamuneerchaudhary\Slipway\Model\CacheDef;
use Usamamuneerchaudhary\Slipway\Model\Contribution;
use Usamamuneerchaudhary\Slipway\Model\Step;
use Usamamuneerchaudhary\Slipway\Support\ServiceCatalog;

/**
 * Shared behaviour for test runners (Pest, PHPUnit): prepare a Laravel .env, run the
 * suite, and request any service containers (mysql, postgres, redis) the tests need.
 *
 * Options:
 *   parallel     true, or the number of worker processes
 *   shards       split the suite across this many jobs (Pest only)
 *   coverage     true, or a minimum percentage
 *   services     ['mysql', 'redis'] or ['mysql' => ['version' => '8.0', 'tmpfs' => true]]
 *   testsuite    run one test suite
 *   prepare_env  copy .env.example and generate a key first (default true)
 */
abstract class AbstractTestStep extends AbstractStep implements CachesResults
{
    public const string CACHE_DIR = '.slipway-cache/phpunit/';

    private bool $resultCache = false;

    /** Binary relative to the project root, e.g. "vendor/bin/pest". */
    abstract protected function binary(): string;

    abstract protected function label(): string;

    /** Flags enabling parallel execution, or null if the runner has none built in. */
    abstract protected function parallelFlag(): ?string;

    /**
     * Arguments that collect coverage. `true` = report only; an int is a minimum percentage.
     * Throw InvalidArgumentException if the runner cannot enforce a minimum.
     */
    abstract protected function coverageArgs(bool|int $coverage): string;

    /**
     * Arguments that run one shard of the suite, reading $SLIPWAY_SHARD and $SLIPWAY_SHARD_TOTAL,
     * or null if the runner cannot shard.
     */
    protected function shardArgs(): ?string
    {
        return null;
    }

    public function withResultCache(bool $enabled): static
    {
        $copy = clone $this;
        $copy->resultCache = $enabled;

        return $copy;
    }

    public function contribute(array $options): Contribution
    {
        $services = [];
        if (array_key_exists('services', $options)) {
            if (! is_array($options['services'])) {
                throw new InvalidArgumentException('option [services] must be of type list (or a map of service => options)');
            }
            $services = ServiceCatalog::parse($options['services']);
            unset($options['services']);
        }

        $o = $this->options($options, [
            'parallel' => 'bool|int',
            'shards' => 'int',
            'coverage' => 'bool|int',
            'testsuite' => 'string',
            'prepare_env' => 'bool',
        ]);

        $cmd = $this->binary();

        $parallel = $o['parallel'] ?? false;
        if ($parallel !== false) {
            $flag = $this->parallelFlag();
            if ($flag === null) {
                throw new InvalidArgumentException('option [parallel] is not supported by ' . $this->label());
            }
            if (is_int($parallel) && ($parallel < 1 || $parallel > 256)) {
                throw new InvalidArgumentException('option [parallel] must be true or a number of processes from 1 to 256');
            }
            $cmd .= ' ' . $flag . (is_int($parallel) ? ' --processes=' . $parallel : '');
        }

        $coverage = $o['coverage'] ?? false;
        if ($coverage !== false) {
            if (is_int($coverage) && ($coverage < 1 || $coverage > 100)) {
                throw new InvalidArgumentException('option [coverage] must be true or a minimum percentage from 1 to 100');
            }
            $cmd .= ' ' . $this->coverageArgs($coverage);
        }

        if (isset($o['testsuite'])) {
            $cmd .= ' --testsuite=' . $this->shellSafe($o['testsuite'], 'testsuite');
        }

        $shards = $o['shards'] ?? 1;
        if ($shards < 1 || $shards > 256) {
            throw new InvalidArgumentException('option [shards] must be a number of shards from 1 to 256');
        }
        if ($shards > 1) {
            $shardArgs = $this->shardArgs();
            if ($shardArgs === null) {
                throw new InvalidArgumentException('option [shards] is not supported by ' . $this->label() . '. Use Pest, or a stage-level "shards" with your own command reading $SLIPWAY_SHARD and $SLIPWAY_SHARD_TOTAL');
            }
            if (is_int($coverage)) {
                throw new InvalidArgumentException('option [coverage] cannot enforce a minimum percentage together with [shards]: each shard only runs part of the suite. Use coverage => true, or merge the shard reports yourself');
            }
            $cmd .= ' ' . $shardArgs;
        }

        if ($this->resultCache) {
            $cmd .= ' --cache-directory=' . rtrim(static::CACHE_DIR, '/');
        }

        $steps = [];
        if (($o['prepare_env'] ?? true) === true) {
            $steps[] = Step::run(
                'Prepare Laravel environment',
                "[ -f .env ] || cp .env.example .env\n" . Step::ARTISAN . ' key:generate --no-interaction'
            );
        }
        $steps[] = Step::run('Run tests (' . $this->label() . ')', $cmd);

        $contribution = (new Contribution($steps))
            ->withServices(array_keys($services))
            ->withEnv(['APP_ENV' => 'testing']);

        $serviceOptions = array_filter($services, static fn (array $o): bool => $o !== []);
        if ($serviceOptions !== []) {
            $contribution = $contribution->withServiceOptions($serviceOptions);
        }

        if ($shards > 1) {
            $contribution = $contribution->withShards($shards);
        }

        if ($this->resultCache) {
            $contribution = $contribution->withCache(CacheDef::results(strtolower($this->label()), [static::CACHE_DIR]));
        }

        return $coverage !== false ? $contribution->withCoverage('pcov') : $contribution;
    }
}
