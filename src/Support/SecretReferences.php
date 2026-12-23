<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Support;

/** Finds the secrets that GitHub `${{ }}` expressions in an `env` map or `raw` override read. */
final class SecretReferences
{
    /** GitHub creates this one for every run, so there is nothing to declare. */
    private const string AUTOMATIC = 'GITHUB_TOKEN';

    private const string NAMED = '/(?<![\w.-])secrets\s*(?:\.\s*([A-Za-z_][A-Za-z0-9_]*)|\[\s*\'([A-Za-z_][A-Za-z0-9_]*)\'\s*\])/i';

    /**
     * Names read as `secrets.NAME` or `secrets['NAME']`, upper-cased because GitHub ignores their case.
     *
     * @return list<string>
     */
    public static function names(mixed $value): array
    {
        $names = [];
        foreach (self::expressions($value) as $expression) {
            preg_match_all(self::NAMED, $expression, $matches, PREG_SET_ORDER);
            foreach ($matches as $match) {
                $names[strtoupper($match[2] ?? $match[1])] = true;
            }
        }
        unset($names[self::AUTOMATIC]);

        return array_keys($names);
    }

    /**
     * Expressions that read secrets without naming them, such as `toJSON(secrets)` or `secrets[matrix.key]`.
     *
     * @return list<string>
     */
    public static function unnamed(mixed $value): array
    {
        return array_values(array_unique(array_filter(self::expressions($value), static function (string $expression): bool {
            // What is left after the named reads and the quoted text are taken out.
            $rest = (string) preg_replace([self::NAMED, "/'[^']*'/"], '', $expression);

            return preg_match('/(?<![\w.-])secrets(?![\w-])/i', $rest) === 1;
        })));
    }

    /** @return list<string> The text inside every `${{ }}` in a value, at any depth. */
    private static function expressions(mixed $value): array
    {
        if (is_array($value)) {
            return array_merge([], ...array_map(self::expressions(...), array_values($value)));
        }

        if (! is_string($value) || preg_match_all('/\$\{\{\s*(.*?)\s*\}\}/s', $value, $matches) === false) {
            return [];
        }

        return $matches[1];
    }
}
