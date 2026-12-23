<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;
use Usamamuneerchaudhary\Slipway\Tests\Support\GitHubSimulator;
use Usamamuneerchaudhary\Slipway\Tests\Support\ShellHarness;

/** GitHub compares names in an `if` without looking at case, so a deploy job checks its ref itself. */
final class ExactRefTest extends TestCase
{
    private ShellHarness $shell;

    protected function setUp(): void
    {
        $this->shell = new ShellHarness();
    }

    protected function tearDown(): void
    {
        $this->shell->cleanup();
    }

    /** @param array<string,mixed> $environment */
    private function yaml(array $environment): string
    {
        return Fixture::compile(Fixture::minimal([
            'triggers' => ['push' => ['**'], 'tags' => ['**'], 'pull_request' => false],
            'environments' => ['production' => ['via' => 'forge'] + $environment],
            'secrets' => ['FORGE_DEPLOY_URL'],
        ]))->files['github']->contents;
    }

    /** @return iterable<string,array{0:array<string,string>,1:string,2:bool}> */
    public static function refs(): iterable
    {
        yield 'the branch' => [['branch' => 'main'], 'refs/heads/main', true];
        yield 'the branch in another case' => [['branch' => 'main'], 'refs/heads/Main', false];
        yield 'a tag named like the branch' => [['branch' => 'main'], 'refs/tags/main', false];
        yield 'a branch pattern' => [['branch' => 'release/*'], 'refs/heads/release/1.0', true];
        yield 'a branch pattern in another case' => [['branch' => 'release/*'], 'refs/heads/Release/1.0', false];
        yield 'a tag pattern' => [['tag' => 'v*'], 'refs/tags/v1.0', true];
        yield 'a tag pattern in another case' => [['tag' => 'v*'], 'refs/tags/V1.0', false];
        yield 'a branch or a tag, on the tag' => [['branch' => 'main', 'tag' => 'v*'], 'refs/tags/v1.0', true];
        yield 'every branch' => [['branch' => '**'], 'refs/heads/Any/Thing', true];
    }

    /** @param array<string,string> $environment */
    #[DataProvider('refs')]
    public function test_a_deploy_job_stops_before_it_reads_a_secret_when_the_ref_is_not_exact(array $environment, string $ref, bool $deploys): void
    {
        $first = Yaml::parse($this->yaml($environment))['jobs']['deploy-production']['steps'][0];

        $this->assertArrayHasKey('run', $first);
        $this->assertArrayNotHasKey('env', $first);

        $result = $this->shell->run($first['run'], ['GITHUB_REF' => $ref]);
        $this->assertSame($deploys ? 0 : 1, $result['code'], $result['out']);
        $deploys || $this->assertStringContainsString($ref, $result['out']);
    }

    public function test_the_job_condition_alone_lets_another_case_through(): void
    {
        $results = GitHubSimulator::run($this->yaml(['branch' => 'main']), ['event_name' => 'push', 'ref_name' => 'MAIN']);

        $this->assertSame('success', $results['deploy-production'], 'If this changes, the check in the job is no longer needed.');
    }

    public function test_jobs_that_do_not_deploy_have_no_ref_check(): void
    {
        $this->assertSame(1, substr_count($this->yaml(['branch' => 'main']), 'Check the exact branch or tag'));
    }
}
