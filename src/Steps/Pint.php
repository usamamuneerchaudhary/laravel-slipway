<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Steps;

use Usamamuneerchaudhary\Slipway\Contracts\CachesResults;
use Usamamuneerchaudhary\Slipway\Model\CacheDef;
use Usamamuneerchaudhary\Slipway\Model\Contribution;
use Usamamuneerchaudhary\Slipway\Model\Step;
use Usamamuneerchaudhary\Slipway\Support\DiffOnly;

/**
 * Laravel Pint in test (check-only) mode. Fails the build if code style is off.
 *
 * Options:
 *   diff_only  on pull requests, check only the PHP files the pull request changes
 */
final class Pint extends AbstractStep implements CachesResults
{
    public const string CACHE_DIR = '.slipway-cache/pint/';

    private bool $resultCache = false;

    public function withResultCache(bool $enabled): static
    {
        $copy = clone $this;
        $copy->resultCache = $enabled;

        return $copy;
    }

    public function contribute(array $options): Contribution
    {
        $o = $this->options($options, ['diff_only' => 'bool']);

        $command = 'vendor/bin/pint --test';
        $prefix = '';
        if ($this->resultCache) {
            $prefix = 'mkdir -p ' . rtrim(self::CACHE_DIR, '/') . "\n";
            $command .= ' --cache-file=' . self::CACHE_DIR . 'pint.cache';
        }

        $diffOnly = ($o['diff_only'] ?? false) === true;
        if ($diffOnly) {
            $command = DiffOnly::wrap($command, 'Pint');
        }

        $contribution = Contribution::steps(Step::run('Check code style (Pint)', $prefix . $command));

        if ($this->resultCache) {
            $contribution = $contribution->withCache(CacheDef::results('pint', [self::CACHE_DIR]));
        }

        return $diffOnly ? $contribution->withFullHistory() : $contribution;
    }
}
