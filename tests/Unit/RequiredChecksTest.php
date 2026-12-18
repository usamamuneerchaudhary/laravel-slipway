<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Usamamuneerchaudhary\Slipway\Support\RequiredChecks;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;

final class RequiredChecksTest extends TestCase
{
    public function test_it_expands_matrix_jobs_to_one_name_per_php_version(): void
    {
        $pipeline = Fixture::compile(Fixture::minimal([
            'php' => ['8.3', '8.4'],
            'stages' => ['test' => ['matrix' => true, 'steps' => ['pest']]],
        ]))->pipeline;

        $names = RequiredChecks::github($pipeline);

        $this->assertContains('Slipway: pipeline drift check', $names);
        $this->assertContains('Test (PHP 8.3)', $names);
        $this->assertContains('Test (PHP 8.4)', $names);
        $this->assertNotContains('Test (PHP ${{ matrix.php }})', $names);
    }
}
