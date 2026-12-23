<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Support;

/** Says how a POSIX shell (or bash) would read one position in a script. */
final class ShellQuoting
{
    /** Variables expand here: unquoted, in double quotes, or in a heredoc with a plain delimiter. */
    public const string EXPANDS = 'expands';

    public const string SINGLE_QUOTED = 'single';

    /** Inside $'...', which bash reads like single quotes with escapes. */
    public const string ANSI_QUOTED = 'ansi';

    /** In a heredoc whose delimiter is quoted, so nothing in it expands. */
    public const string QUOTED_HEREDOC = 'heredoc';

    public static function at(string $script, int $offset): string
    {
        $stack = ['plain'];
        $heredocs = [];
        $i = 0;

        while ($i < $offset) {
            $state = $stack[count($stack) - 1];
            $char = $script[$i];

            if ($state === self::SINGLE_QUOTED) {
                $char === "'" && array_pop($stack);
                $i++;
                continue;
            }

            if ($char === '\\') {
                $i += 2;
                continue;
            }

            if ($state === self::ANSI_QUOTED) {
                $char === "'" && array_pop($stack);
                $i++;
                continue;
            }

            if ($char === '$' && ($script[$i + 1] ?? '') === '(') {
                $stack[] = 'plain';
                $i += 2;
                continue;
            }

            if ($char === '"') {
                $state === 'double' ? array_pop($stack) : $stack[] = 'double';
                $i++;
                continue;
            }

            if ($state === 'double') {
                $i++;
                continue;
            }

            if ($char === "\n" && $heredocs !== []) {
                $i++;
                foreach ($heredocs as [$delimiter, $stripsTabs, $quoted]) {
                    $end = '/^' . ($stripsTabs ? '\t*' : '') . preg_quote($delimiter, '/') . '$\n?/m';
                    $found = preg_match($end, $script, $m, PREG_OFFSET_CAPTURE, $i) === 1;
                    $next = $found ? $m[0][1] + strlen($m[0][0]) : strlen($script);
                    if ($offset < $next) {
                        return $quoted ? self::QUOTED_HEREDOC : self::EXPANDS;
                    }
                    $i = $next;
                }
                $heredocs = [];
                continue;
            }

            if ($char === '#' && ($i === 0 || str_contains(" \t\n;&|(", $script[$i - 1]))) {
                $i += strcspn($script, "\n", $i);
                continue;
            }

            if ($char === '<' && preg_match('/\G<<<|\G<<(-?)[ \t]*([\'"\\\\]?)([A-Za-z_][\w.-]*)[\'"]?/', $script, $m, 0, $i) === 1) {
                isset($m[3]) && $heredocs[] = [$m[3], $m[1] === '-', $m[2] !== ''];
                $i += strlen($m[0]);
                continue;
            }

            if ($char === "'") {
                $stack[] = ($script[$i - 1] ?? '') === '$' && $i > 0 ? self::ANSI_QUOTED : self::SINGLE_QUOTED;
            } elseif ($char === '(') {
                $stack[] = 'plain';
            } elseif ($char === ')' && count($stack) > 1) {
                array_pop($stack);
            }
            $i++;
        }

        $state = $stack[count($stack) - 1];

        return in_array($state, [self::SINGLE_QUOTED, self::ANSI_QUOTED], true) ? $state : self::EXPANDS;
    }
}
