<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Steps;

use InvalidArgumentException;
use Usamamuneerchaudhary\Slipway\Contracts\CachesResults;
use Usamamuneerchaudhary\Slipway\Model\CacheDef;
use Usamamuneerchaudhary\Slipway\Model\Contribution;
use Usamamuneerchaudhary\Slipway\Model\Step;
use Usamamuneerchaudhary\Slipway\Support\DiffOnly;

/**
 * Static analysis with PHPStan/Larastan. Rules live in your phpstan.neon;
 * `level` overrides it from CI when you want a stricter gate than local runs.
 *
 * Options:
 *   level         0-10 or "max"
 *   memory_limit  default "1G"
 *   diff_only     on pull requests, analyse only the PHP files the pull request changes
 *   tmp_dir       the tmpDir your phpstan.neon sets, if it sets one. The result cache is kept there.
 *                 Without it, PHPStan's default tmpDir is moved into the project (through TMPDIR) so it can be cached.
 */
final class Larastan extends AbstractStep implements CachesResults
{
    public const string CACHE_DIR = '.slipway-cache/phpstan/';

    private bool $resultCache = false;

    public function withResultCache(bool $enabled): static
    {
        $copy = clone $this;
        $copy->resultCache = $enabled;

        return $copy;
    }

    public function contribute(array $options): Contribution
    {
        $o = $this->options($options, [
            'level' => 'int|string',
            'memory_limit' => 'string',
            'diff_only' => 'bool',
            'tmp_dir' => 'string',
        ]);

        $cmd = 'vendor/bin/phpstan analyse --no-progress --no-interaction';

        if (isset($o['level'])) {
            $level = (string) $o['level'];
            if ($level !== 'max' && preg_match('/^\d{1,2}$/D', $level) !== 1) {
                throw new InvalidArgumentException('option [level] must be 0-10 or "max"');
            }
            $cmd .= ' --level=' . $level;
        }

        $cmd .= ' --memory-limit=' . $this->shellSafe((string) ($o['memory_limit'] ?? '1G'), 'memory_limit');

        $cacheDir = null;
        if (isset($o['tmp_dir'])) {
            $tmpDir = $this->shellSafe($o['tmp_dir'], 'tmp_dir');
            if (str_starts_with($tmpDir, '/') || preg_match('#(^|/)\.\.(/|$)#', $tmpDir) === 1) {
                throw new InvalidArgumentException('option [tmp_dir] must be a path inside the project, as in your phpstan.neon');
            }
            $cacheDir = rtrim($tmpDir, '/') . '/';
        }

        $prefix = '';
        if ($this->resultCache && $cacheDir === null) {
            $cacheDir = self::CACHE_DIR;
            $prefix = 'mkdir -p ' . rtrim(self::CACHE_DIR, '/') . "\n";
            $cmd = 'TMPDIR="$PWD/' . rtrim(self::CACHE_DIR, '/') . '" ' . $cmd;
        }

        $diffOnly = ($o['diff_only'] ?? false) === true;
        if ($diffOnly) {
            $cmd = DiffOnly::wrap($cmd, 'PHPStan');
        }

        $contribution = Contribution::steps(Step::run('Static analysis (Larastan)', $prefix . $cmd));

        if ($this->resultCache && $cacheDir !== null) {
            $contribution = $contribution->withCache(CacheDef::results('phpstan', [$cacheDir]));
        }

        return $diffOnly ? $contribution->withFullHistory() : $contribution;
    }
}
