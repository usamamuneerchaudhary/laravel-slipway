<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Support;

use RuntimeException;
use Symfony\Component\Yaml\Yaml;

/**
 * Works out which jobs of a generated workflow GitHub would run, by its documented rules:
 *
 *   - a job without a status function in its `if` has an implicit success(), which is false when any
 *     job in its chain of needs failed, was cancelled or was skipped, however far up;
 *   - always(), failure() and cancelled() replace that implicit check;
 *   - comparing strings ignores case.
 */
final class GitHubSimulator
{
    /** @var array<string,array<string,mixed>> */
    private array $jobs;

    /** @var array<string,string> */
    private array $results = [];

    /** @var list<string> */
    private array $tokens = [];

    private int $at = 0;

    private string $current = '';

    /** @param array<string,string> $github The `github` context: event_name, ref_type, ref_name. */
    private function __construct(string $yaml, private readonly array $github)
    {
        $this->jobs = Yaml::parse($yaml)['jobs'];
    }

    /**
     * @param array<string,string> $github
     * @param array<string,string> $outcomes Job id => the result it has when it does run (default success).
     * @return array<string,string> Job id => success, failure, cancelled or skipped.
     */
    public static function run(string $yaml, array $github, array $outcomes = []): array
    {
        $simulator = new self($yaml, $github + ['ref_type' => 'branch', 'ref_name' => 'main']);

        foreach ($simulator->jobs as $id => $job) {
            $simulator->results[$id] = $simulator->starts((string) $id, $job) ? ($outcomes[$id] ?? 'success') : 'skipped';
        }

        return $simulator->results;
    }

    /** @param array<string,mixed> $job */
    private function starts(string $id, array $job): bool
    {
        $if = (string) ($job['if'] ?? '');
        $hasStatusFunction = preg_match('/\b(always|failure|cancelled|success)\(\)/', $if) === 1;

        if (! $hasStatusFunction && ! $this->chainSucceeded($id)) {
            return false;
        }

        return $if === '' || $this->evaluate($id, $if);
    }

    private function chainSucceeded(string $id): bool
    {
        foreach ((array) ($this->jobs[$id]['needs'] ?? []) as $need) {
            if ($this->results[$need] !== 'success' || ! $this->chainSucceeded($need)) {
                return false;
            }
        }

        return true;
    }

    private function evaluate(string $id, string $expression): bool
    {
        preg_match_all("/'[^']*'|&&|\\|\\||==|[!(),]|[A-Za-z_][A-Za-z0-9_.-]*/", $expression, $matches);
        $this->tokens = $matches[0];
        $this->at = 0;
        $this->current = $id;

        $value = $this->either();
        if ($this->at !== count($this->tokens)) {
            throw new RuntimeException("Could not read [{$expression}] past token {$this->at}.");
        }

        return (bool) $value;
    }

    private function either(): mixed
    {
        $left = $this->both();
        while ($this->accept('||')) {
            $right = $this->both();
            $left = $left ?: $right;
        }

        return $left;
    }

    private function both(): mixed
    {
        $left = $this->comparison();
        while ($this->accept('&&')) {
            $right = $this->comparison();
            $left = $left ? $right : $left;
        }

        return $left;
    }

    private function comparison(): mixed
    {
        $left = $this->unary();

        return $this->accept('==') ? strcasecmp((string) $left, (string) $this->unary()) === 0 : $left;
    }

    private function unary(): mixed
    {
        if ($this->accept('!')) {
            return ! $this->unary();
        }

        if ($this->accept('(')) {
            $value = $this->either();
            $this->expect(')');

            return $value;
        }

        $token = $this->tokens[$this->at++] ?? throw new RuntimeException('Unexpected end of expression.');

        if ($token[0] === "'") {
            return substr($token, 1, -1);
        }

        if ($this->accept('(')) {
            $arguments = [];
            while (! $this->accept(')')) {
                $arguments[] = $this->either();
                $this->accept(',');
            }

            return match ($token) {
                'always' => true,
                'cancelled' => false,
                'success' => $this->chainSucceeded($this->current),
                'startsWith' => stripos((string) $arguments[0], (string) $arguments[1]) === 0,
                default => throw new RuntimeException("Unknown function [{$token}]."),
            };
        }

        if (preg_match('/^github\.(\w+)$/', $token, $m) === 1) {
            return $this->github[$m[1]] ?? '';
        }

        if (preg_match('/^needs\.(.+)\.result$/', $token, $m) === 1) {
            $needs = (array) ($this->jobs[$this->current]['needs'] ?? []);
            if (! in_array($m[1], $needs, true)) {
                throw new RuntimeException("[{$this->current}] reads the result of [{$m[1]}], which it does not need.");
            }

            return $this->results[$m[1]];
        }

        throw new RuntimeException("Unknown value [{$token}].");
    }

    private function accept(string $token): bool
    {
        if (($this->tokens[$this->at] ?? null) !== $token) {
            return false;
        }

        $this->at++;

        return true;
    }

    private function expect(string $token): void
    {
        if (! $this->accept($token)) {
            throw new RuntimeException("Expected [{$token}].");
        }
    }
}
