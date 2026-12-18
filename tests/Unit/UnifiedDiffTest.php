<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Usamamuneerchaudhary\Slipway\Support\UnifiedDiff;

final class UnifiedDiffTest extends TestCase
{
    public function test_it_shows_a_changed_line_in_unified_format(): void
    {
        $diff = UnifiedDiff::render("alpha\nbravo\ncharlie\n", "alpha\nBRAVO\ncharlie\n", 'ci.yml');

        $this->assertSame(implode("\n", [
            '--- a/ci.yml',
            '+++ b/ci.yml',
            '@@ -1,3 +1,3 @@',
            ' alpha',
            '-bravo',
            '+BRAVO',
            ' charlie',
        ]), $diff);
    }

    public function test_it_treats_windows_line_endings_as_the_same_as_unix(): void
    {
        $diff = UnifiedDiff::render("a\r\nb\r\n", "a\nb\n", 'file.yml');

        $this->assertSame("--- a/file.yml\n+++ b/file.yml", $diff);
    }

    public function test_it_caps_a_long_diff(): void
    {
        $old = implode("\n", array_map(static fn (int $i): string => 'old-' . $i, range(1, 60))) . "\n";
        $new = implode("\n", array_map(static fn (int $i): string => 'new-' . $i, range(1, 60))) . "\n";

        $diff = UnifiedDiff::render($old, $new, 'big.yml', 12);
        $lines = explode("\n", $diff);

        $this->assertCount(13, $lines);
        $this->assertSame('... (111 more lines truncated)', $lines[12]);
        $this->assertSame('--- a/big.yml', $lines[0]);
    }
}
