<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Support;

/**
 * A small unified diff. The algorithm is pure PHP so CI images do not need a `diff` binary.
 */
final class UnifiedDiff
{
    public const int DEFAULT_LIMIT = 80;

    /**
     * @param  string  $from  The file on disk (old).
     * @param  string  $to  The compiled file (new).
     */
    public static function render(string $from, string $to, string $path, int $limit = self::DEFAULT_LIMIT): string
    {
        $old = self::lines($from);
        $new = self::lines($to);
        $edits = self::edits($old, $new);

        $out = [
            '--- a/' . $path,
            '+++ b/' . $path,
        ];

        foreach (self::hunks($edits) as $hunk) {
            $out[] = $hunk;
        }

        if ($limit < 1 || count($out) <= $limit) {
            return implode("\n", $out);
        }

        $kept = array_slice($out, 0, $limit);
        $kept[] = '... (' . (count($out) - $limit) . ' more lines truncated)';

        return implode("\n", $kept);
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if ($text === '') {
            return [];
        }

        $lines = explode("\n", $text);
        if ($lines !== [] && $lines[array_key_last($lines)] === '') {
            array_pop($lines);
        }

        return $lines;
    }

    /**
     * @param  list<string>  $old
     * @param  list<string>  $new
     * @return list<array{0:'eq'|'del'|'ins', 1:string}>
     */
    private static function edits(array $old, array $new): array
    {
        $n = count($old);
        $m = count($new);
        $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));

        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $old[$i] === $new[$j]
                    ? $lcs[$i + 1][$j + 1] + 1
                    : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }

        $edits = [];
        $i = 0;
        $j = 0;
        while ($i < $n && $j < $m) {
            if ($old[$i] === $new[$j]) {
                $edits[] = ['eq', $old[$i]];
                $i++;
                $j++;
            } elseif ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1]) {
                $edits[] = ['del', $old[$i]];
                $i++;
            } else {
                $edits[] = ['ins', $new[$j]];
                $j++;
            }
        }

        while ($i < $n) {
            $edits[] = ['del', $old[$i]];
            $i++;
        }
        while ($j < $m) {
            $edits[] = ['ins', $new[$j]];
            $j++;
        }

        return $edits;
    }

    /**
     * @param  list<array{0:'eq'|'del'|'ins', 1:string}>  $edits
     * @return list<string>
     */
    private static function hunks(array $edits): array
    {
        $count = count($edits);
        if ($count === 0) {
            return [];
        }

        $changed = [];
        foreach ($edits as $i => $edit) {
            if ($edit[0] !== 'eq') {
                $changed[] = $i;
            }
        }

        if ($changed === []) {
            return [];
        }

        $context = 3;
        $ranges = [];
        $start = max(0, $changed[0] - $context);
        $end = min($count - 1, $changed[0] + $context);

        foreach (array_slice($changed, 1) as $index) {
            $lo = max(0, $index - $context);
            $hi = min($count - 1, $index + $context);
            if ($lo <= $end + 1) {
                $end = max($end, $hi);
            } else {
                $ranges[] = [$start, $end];
                $start = $lo;
                $end = $hi;
            }
        }
        $ranges[] = [$start, $end];

        $oldAt = 1;
        $newAt = 1;
        $cursor = 0;
        $lines = [];

        foreach ($ranges as [$from, $to]) {
            while ($cursor < $from) {
                if ($edits[$cursor][0] !== 'ins') {
                    $oldAt++;
                }
                if ($edits[$cursor][0] !== 'del') {
                    $newAt++;
                }
                $cursor++;
            }

            $hunkOld = $oldAt;
            $hunkNew = $newAt;
            $oldCount = 0;
            $newCount = 0;
            $body = [];

            for ($i = $from; $i <= $to; $i++) {
                [$kind, $text] = $edits[$i];
                if ($kind === 'eq') {
                    $body[] = ' ' . $text;
                    $oldCount++;
                    $newCount++;
                } elseif ($kind === 'del') {
                    $body[] = '-' . $text;
                    $oldCount++;
                } else {
                    $body[] = '+' . $text;
                    $newCount++;
                }
            }

            $lines[] = sprintf('@@ -%d,%d +%d,%d @@', $hunkOld, $oldCount, $hunkNew, $newCount);
            foreach ($body as $line) {
                $lines[] = $line;
            }

            for ($i = $from; $i <= $to; $i++) {
                if ($edits[$i][0] !== 'ins') {
                    $oldAt++;
                }
                if ($edits[$i][0] !== 'del') {
                    $newAt++;
                }
            }
            $cursor = $to + 1;
        }

        return $lines;
    }
}
