<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Usamamuneerchaudhary\Slipway\Support\Actionlint;

final class ActionlintTest extends TestCase
{
    public function test_it_lints_from_stdin_without_shellcheck(): void
    {
        $seen = null;
        $actionlint = new Actionlint(static function (array $args, string $stdin) use (&$seen): array {
            $seen = [$args, $stdin];

            return ['exit' => 0, 'stdout' => '', 'stderr' => ''];
        });

        $this->assertSame([], $actionlint->lint("name: CI\n", '.github/workflows/slipway.yml'));
        $this->assertSame(['-no-color', '-oneline', '-shellcheck=', '-pyflakes=', '-stdin-filename', '.github/workflows/slipway.yml', '-'], $seen[0]);
        $this->assertSame("name: CI\n", $seen[1]);
    }

    public function test_problems_are_returned_one_per_line(): void
    {
        $actionlint = new Actionlint(static fn (array $args, string $stdin): array => [
            'exit' => 1,
            'stdout' => "a.yml:1:1: first [syntax-check]\na.yml:2:1: second [expression]\n",
            'stderr' => '',
        ]);

        $this->assertSame(['a.yml:1:1: first [syntax-check]', 'a.yml:2:1: second [expression]'], $actionlint->lint('x', 'a.yml'));
    }

    public function test_a_failure_to_run_is_reported_rather_than_ignored(): void
    {
        $actionlint = new Actionlint(static fn (array $args, string $stdin): array => ['exit' => 3, 'stdout' => '', 'stderr' => 'invalid flag']);

        $this->assertSame(['actionlint could not check a.yml: invalid flag'], $actionlint->lint('x', 'a.yml'));
    }

    public function test_it_is_unavailable_when_the_binary_cannot_run(): void
    {
        $this->assertFalse((new Actionlint(static fn (array $args, string $stdin): array => ['exit' => 127, 'stdout' => '', 'stderr' => '']))->available());
        $this->assertTrue((new Actionlint(static fn (array $args, string $stdin): array => ['exit' => 0, 'stdout' => '1.7.7', 'stderr' => '']))->available());
    }
}
