<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Drivers;

use InvalidArgumentException;
use Usamamuneerchaudhary\Slipway\Contracts\Driver;
use Usamamuneerchaudhary\Slipway\Contracts\ReportsDiagnostics;
use Usamamuneerchaudhary\Slipway\Model\Job;
use Usamamuneerchaudhary\Slipway\Model\Service;
use Usamamuneerchaudhary\Slipway\Model\Step;
use Usamamuneerchaudhary\Slipway\Support\Shell;

abstract class AbstractDriver implements Driver, ReportsDiagnostics
{
    /** Name of the single build artifact shared between jobs (where the provider names it). */
    protected const ARTIFACT_NAME = 'slipway-build';

    /** @var list<string> Warnings from the current render. */
    protected array $diagnostics = [];

    /** @return list<string> */
    public function diagnostics(): array
    {
        return $this->diagnostics;
    }

    /** Call at the start of render(): drivers are shared, so warnings must not leak between renders. */
    protected function beginRender(): void
    {
        $this->diagnostics = [];
    }

    protected function diagnose(string $message): void
    {
        if (! in_array($message, $this->diagnostics, true)) {
            $this->diagnostics[] = $message;
        }
    }

    /**
     * Merge the driver's `raw` overrides into the generated document.
     *
     *   maps merge recursively; lists and scalars replace
     *   'key' => null      removes a key the generated document has (a key it lacks is added as null)
     *   'key+' => [...]    appends to the list at key
     *   '+key' => [...]    prepends to the list at key
     *
     * @param array<mixed> $document
     * @param mixed        $raw
     * @return array<mixed>
     * @throws RenderException
     */
    protected function mergeRaw(array $document, mixed $raw): array
    {
        if ($raw === null || $raw === []) {
            return $document;
        }

        if (! is_array($raw)) {
            throw new RenderException(['raw: must be an array merged into the generated YAML.']);
        }

        $errors = [];
        $merged = $this->mergeNode($document, $raw, 'raw', $errors);

        if ($errors !== []) {
            throw new RenderException($errors);
        }

        return $merged;
    }

    /**
     * @param array<mixed> $base
     * @param array<mixed> $override
     * @param list<string> $errors
     * @return array<mixed>
     */
    private function mergeNode(array $base, array $override, string $path, array &$errors): array
    {
        foreach ($override as $key => $value) {
            $at = $path . '.' . $key;
            $marker = null;
            $target = $key;

            if (is_string($key) && strlen($key) > 1 && str_ends_with($key, '+')) {
                $marker = 'append';
                $target = substr($key, 0, -1);
            } elseif (is_string($key) && strlen($key) > 1 && str_starts_with($key, '+')) {
                $marker = 'prepend';
                $target = substr($key, 1);
            }

            if ($marker !== null) {
                if (! is_array($value) || ! array_is_list($value)) {
                    $errors[] = "{$at}: must be a list of items to {$marker}.";
                    continue;
                }

                $existing = $base[$target] ?? [];
                if (! is_array($existing) || ! array_is_list($existing)) {
                    $errors[] = "{$at}: [{$target}] is not a list in the generated YAML, so items cannot be {$marker}ed to it.";
                    continue;
                }

                $base[$target] = $marker === 'append' ? [...$existing, ...$value] : [...$value, ...$existing];
                continue;
            }

            if ($value === null && array_key_exists($key, $base)) {
                unset($base[$key]);
                continue;
            }

            if (is_array($value) && $value !== [] && ! array_is_list($value)) {
                $current = $base[$key] ?? null;
                if ($current === null || (is_array($current) && ($current === [] || ! array_is_list($current)))) {
                    $base[$key] = $this->mergeNode(is_array($current) ? $current : [], $value, $at, $errors);
                    continue;
                }
            }

            $base[$key] = $value;
        }

        return $base;
    }

    /**
     * Report `raw` entries that name a job Slipway did not generate. An entry that is not a complete job
     * is the classic mistake (a job was renamed or removed and its override stayed behind), so it is
     * an error; a complete job is accepted with a warning.
     *
     * @param array<mixed> $document     The merged document.
     * @param array<mixed> $rawJobs      The jobs part of `raw`.
     * @param list<string> $generated    Job ids Slipway generated.
     * @param callable(array<mixed>):list<string> $missing Keys a job lacks to be runnable.
     * @param list<string> $errors
     */
    protected function checkRawJobs(array $document, array $rawJobs, array $generated, string $rawPath, callable $missing, array &$errors): void
    {
        foreach ($rawJobs as $id => $job) {
            $id = (string) $id;
            if (in_array($id, $generated, true) || ! array_key_exists($id, $document) || ! is_array($document[$id])) {
                continue;
            }

            $lacks = $missing($document[$id]);
            if ($lacks === []) {
                $this->diagnose("{$this->label()}: {$rawPath}.{$id} adds a job that Slipway does not generate.");
                continue;
            }

            $hints = $this->closest($id, $generated);
            $errors[] = "{$rawPath}.{$id}: Slipway generates no job [{$id}], so this override creates a job without "
                . implode(' or ', $lacks) . '. Generated jobs: ' . implode(', ', $generated) . '.'
                . match (count($hints)) {
                    0 => '',
                    1 => " Did you mean [{$hints[0]}]?",
                    default => ' Did you mean one of [' . implode(', ', $hints) . ']?',
                };
        }
    }

    /**
     * Generated job ids the user probably meant: one close spelling, or else every job that shares a
     * word with the given id (a job that was split, such as "quality" into "quality-pint" and
     * "quality-larastan").
     *
     * @param list<string> $candidates
     * @return list<string>
     */
    protected function closest(string $value, array $candidates): array
    {
        $best = null;
        $bestDistance = PHP_INT_MAX;
        foreach ($candidates as $candidate) {
            $distance = levenshtein($value, $candidate);
            if ($distance < $bestDistance) {
                $best = $candidate;
                $bestDistance = $distance;
            }
        }

        if ($best !== null && $bestDistance <= max(2, intdiv(strlen($value), 4))) {
            return [$best];
        }

        $words = array_filter(preg_split('/[^a-z0-9]+/', strtolower($value)) ?: [], static fn (string $w): bool => strlen($w) >= 3);
        $related = [];
        foreach ($candidates as $candidate) {
            $theirs = preg_split('/[^a-z0-9]+/', strtolower($candidate)) ?: [];
            if (array_intersect($words, $theirs) !== []) {
                $related[] = $candidate;
            }
        }

        return $related;
    }

    /**
     * Env vars for a job: user env, then service connection settings.
     *
     * @param callable(Service):string $hostFor Host name that reaches a service from the job.
     * @return array<string,string>
     */
    protected function jobEnv(Job $job, callable $hostFor): array
    {
        $env = $job->env;

        foreach ($job->services as $service) {
            $host = $hostFor($service);
            foreach ($service->appEnv as $name => $value) {
                $env[$name] = str_replace('{host}', $host, $value);
            }
        }

        return $env;
    }

    /**
     * Translate a neutral artifact path ("vendor/" = directory) to glob syntax ("vendor/**").
     */
    protected function globPath(string $path): string
    {
        return str_ends_with($path, '/') ? $path . '**' : $path;
    }

    /** Neutral directory path without its trailing slash ("vendor/" => "vendor"). */
    protected function bareDir(string $path): string
    {
        return rtrim($path, '/');
    }

    /**
     * Recursive merge for the driver's `raw` overrides: maps merge, lists and scalars replace.
     *
     * @param array<mixed> $base
     * @param array<mixed> $override
     * @return array<mixed>
     */
    protected function deepMerge(array $base, array $override): array
    {
        foreach ($override as $key => $value) {
            if (is_array($value) && isset($base[$key]) && is_array($base[$key])
                && ! array_is_list($value) && ! array_is_list($base[$key])) {
                $base[$key] = $this->deepMerge($base[$key], $value);
            } else {
                $base[$key] = $value;
            }
        }

        return $base;
    }

    /**
     * @param array<string,mixed> $given
     * @param list<string>        $allowed
     */
    protected function assertOptions(array $given, array $allowed): void
    {
        foreach (array_keys($given) as $key) {
            if (! in_array($key, $allowed, true)) {
                throw new InvalidArgumentException(sprintf(
                    '%s: unknown option [%s]; allowed: %s',
                    $this->name(),
                    $key,
                    implode(', ', $allowed)
                ));
            }
        }
    }

    /** @param array<string,mixed> $options */
    protected function stringOption(array $options, string $key, string $default): string
    {
        $value = $options[$key] ?? $default;
        if (! is_string($value) || $value === '') {
            throw new InvalidArgumentException("{$this->name()}: option [{$key}] must be a non-empty string.");
        }

        return $value;
    }

    /**
     * Reject commands that GitHub would pre-process as expressions, which is the classic
     * script-injection vector. Secrets must be declared on the step, not interpolated.
     */
    protected function assertNoExpressions(Step $step): void
    {
        if ($step->run !== null && str_contains($step->run, '${{')) {
            throw new InvalidArgumentException(
                "Step [{$step->name}] contains a \"\${{ }}\" expression. Pass secrets via the step's \"secrets\" and read them as \$NAME instead."
            );
        }
    }

    /**
     * The shell commands of a job's `success` steps, one script item per step.
     *
     * @return list<string>
     */
    protected function successScripts(Job $job): array
    {
        $out = [];
        foreach ($job->steps as $step) {
            if ($step->type->value === 'run' && $step->runOn === 'success') {
                $out[] = rtrim((string) $step->run, "\n") . "\n";
            }
        }

        return $out;
    }

    /**
     * Setup commands for providers that run jobs in plain containers (Bitbucket, GitLab):
     * PHP extensions and Composer for PHP jobs, apk packages for shell-only jobs, plus Node.
     *
     * @param list<string>|null $override Lines replacing the built-in bootstrap (driver option).
     */
    protected function containerSetup(Job $job, bool $hasPhp, ?array $override): string
    {
        if ($override !== null) {
            $lines = $override;
        } elseif ($hasPhp) {
            $lines = [PhpBootstrap::script($job->extensions, $job->coverage, PhpBootstrap::aptPackagesFor($job->tools))];
            $job->node !== null && $lines[] = $this->nodeInstall($job->node);
            $job->bun !== null && $lines[] = $this->bunInstall($job->bun);
        } elseif ($job->tools !== []) {
            $lines = [PhpBootstrap::alpineScript($job->tools)];
        } else {
            $lines = [];
        }

        return $lines === [] ? '' : $this->failFast(implode("\n", $lines));
    }

    /**
     * Multi-line script items must abort on the first failing command. GitLab only checks the
     * LAST command's exit code of a multi-line item, and Bitbucket's behaviour is not guaranteed,
     * so make it explicit. Single commands are already checked, and scripts that set their own
     * errexit (the deploy script) are left alone.
     */
    protected function failFast(string $script): string
    {
        $script = rtrim($script, "\n");

        if (! str_contains($script, "\n") || preg_match('/^\s*set\s+-[a-z]*e/', $script) === 1) {
            return $script . "\n";
        }

        return "set -e\n" . $script . "\n";
    }

    protected function nodeInstall(string $version): string
    {
        return PhpBootstrap::nodeInstall($version);
    }

    protected function bunInstall(string $version): string
    {
        return PhpBootstrap::bunInstall($version);
    }

    /** Node and Bun caches are keyed on lockfiles, not the PHP version. */
    protected function cacheKeyedByPhp(string $name): bool
    {
        return ! in_array($name, ['node', 'bun'], true);
    }

    /** @param array<string,string> $env */
    protected function shellExports(array $env): string
    {
        $lines = [];
        foreach ($env as $name => $value) {
            $lines[] = 'export ' . $name . '=' . Shell::quote($value);
        }

        return implode("\n", $lines);
    }

    /**
     * Shell that waits (up to 60s) until each service port accepts connections.
     *
     * @param list<int> $ports
     */
    protected function waitForPorts(array $ports, string $host): string
    {
        $template = <<<'SH'
for port in __PORTS__; do
  tries=0
  until php -r 'exit(@fsockopen($argv[1], (int) $argv[2]) ? 0 : 1);' __HOST__ "$port"; do
    tries=$((tries + 1))
    if [ "$tries" -ge 60 ]; then
      echo "Service on port $port did not start in time" >&2
      exit 1
    fi
    sleep 1
  done
done
SH;

        return strtr($template, ['__PORTS__' => implode(' ', $ports), '__HOST__' => Shell::quote($host)]) . "\n";
    }
}
