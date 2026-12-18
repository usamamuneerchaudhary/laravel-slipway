<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Support;

/**
 * Wraps a tool command so that, on a pull request, it only receives the PHP files the pull request
 * changes. `$SLIPWAY_BASE_REF` is the target branch; drivers set it (and fetch the full history)
 * for jobs that contain a diff-only step. Outside a pull request the full command runs.
 *
 * The script never calls `exit`: GitLab and Bitbucket run every step of a job in one shell, so an
 * early exit would skip the steps after it.
 */
final class DiffOnly
{
    public static function wrap(string $command, string $tool): string
    {
        return strtr(<<<'SH'
slipway_diff=0
slipway_files=""
if [ -n "${SLIPWAY_BASE_REF:-}" ]; then
  git fetch --no-tags --quiet origin "$SLIPWAY_BASE_REF" 2>/dev/null || true
  if git rev-parse --verify --quiet "origin/$SLIPWAY_BASE_REF" >/dev/null; then
    slipway_diff=1
    slipway_files="$(git diff --name-only --diff-filter=ACMR "origin/$SLIPWAY_BASE_REF...HEAD" -- '*.php' | tr '\n' ' ')"
  fi
fi
if [ "$slipway_diff" = 1 ] && [ -z "$slipway_files" ]; then
  echo "No PHP files changed against $SLIPWAY_BASE_REF. __TOOL__ skipped."
elif [ "$slipway_diff" = 1 ]; then
  echo "__TOOL__ checks the PHP files changed against $SLIPWAY_BASE_REF."
  __COMMAND__ $slipway_files
else
  __COMMAND__
fi
SH, ['__COMMAND__' => $command, '__TOOL__' => $tool]);
    }
}
