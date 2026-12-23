<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Usamamuneerchaudhary\Slipway\Support\GitHubDoctor;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;

final class GitHubDoctorTest extends TestCase
{
    private const VALUE = 'hunter2-must-never-be-printed';

    public function test_it_reports_present_and_missing_names_without_printing_values(): void
    {
        $pipeline = Fixture::compile(Fixture::full(['drivers' => ['github' => true]]))->pipeline;
        $doctor = new GitHubDoctor($this->scripted([
            [['auth', 'status'], ['exit' => 0, 'stdout' => "ok\n" . self::VALUE, 'stderr' => '']],
            [['repo', 'view', '--json', 'nameWithOwner', '--jq', '.nameWithOwner'], ['exit' => 0, 'stdout' => "acme/app\n", 'stderr' => '']],
            [['secret', 'list', '--json', 'name', '--jq', '.[].name'], ['exit' => 0, 'stdout' => "SSH_PRIVATE_KEY\nSSH_KNOWN_HOSTS\n" . self::VALUE . "\n", 'stderr' => '']],
            [['api', 'repos/acme/app/environments', '--jq', '.environments[].name'], ['exit' => 0, 'stdout' => "production\n", 'stderr' => '']],
            [['secret', 'list', '--env', 'production', '--json', 'name', '--jq', '.[].name'], ['exit' => 0, 'stdout' => "STAGING_URL\n", 'stderr' => '']],
        ]));

        $report = $doctor->diagnose($pipeline);
        $text = implode("\n", $report['lines']);

        $this->assertFalse($report['ok']);
        $this->assertStringContainsString('Repository: acme/app', $text);
        $this->assertStringContainsString('Environment [production] exists.', $text);
        $this->assertStringContainsString('Environment [staging] is missing.', $text);
        $this->assertStringContainsString('Secret [SSH_PRIVATE_KEY] is present.', $text);
        $this->assertStringContainsString('Secret [STAGING_URL] is present.', $text);
        $this->assertStringContainsString('Secret [SLACK_WEBHOOK] is missing from the repository and every environment.', $text);
        $this->assertStringNotContainsString(self::VALUE, $text);
    }

    public function test_a_list_gh_cannot_read_is_not_reported_as_missing_names(): void
    {
        $doctor = new GitHubDoctor(static fn (array $args): array => match ($args[0]) {
            'repo' => ['exit' => 0, 'stdout' => 'acme/app', 'stderr' => ''],
            'secret' => ['exit' => 1, 'stdout' => '', 'stderr' => 'HTTP 403'],
            default => ['exit' => 0, 'stdout' => "staging\nproduction", 'stderr' => ''],
        });

        $report = $doctor->diagnose(Fixture::compile(Fixture::full(['drivers' => ['github' => true]]))->pipeline);
        $text = implode("\n", $report['lines']);

        $this->assertFalse($report['ok']);
        $this->assertStringContainsString('gh could not list the repository secrets', $text);
        $this->assertStringNotContainsString('is missing', $text);
    }

    public function test_it_fails_when_gh_is_missing_or_unauthenticated(): void
    {
        $pipeline = Fixture::compile(Fixture::minimal())->pipeline;
        $doctor = new GitHubDoctor(static fn (): array => ['exit' => 127, 'stdout' => '', 'stderr' => 'gh not found']);

        $report = $doctor->diagnose($pipeline);

        $this->assertFalse($report['ok']);
        $this->assertStringContainsString('gh is missing or not authenticated', implode("\n", $report['lines']));
    }

    /**
     * @param  list<array{0: list<string>, 1: array{exit: int, stdout: string, stderr: string}}>  $script
     * @return callable(list<string>): array{exit: int, stdout: string, stderr: string}
     */
    private function scripted(array $script): callable
    {
        return function (array $args) use ($script): array {
            foreach ($script as [$expected, $result]) {
                if ($expected === $args) {
                    return $result;
                }
            }

            $this->fail('Unexpected gh invocation: ' . implode(' ', $args));
        };
    }
}
