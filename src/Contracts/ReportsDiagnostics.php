<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Contracts;

/**
 * PUBLIC API. A driver that reports warnings about its last render, e.g. a `raw` override that
 * adds a job Slipway does not generate. The compiler shows them with its own warnings.
 */
interface ReportsDiagnostics
{
    /** @return list<string> Warnings from the most recent render() call. */
    public function diagnostics(): array;
}
