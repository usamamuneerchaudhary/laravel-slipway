<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Usamamuneerchaudhary\Slipway\Config\ConfigException;
use Usamamuneerchaudhary\Slipway\Support\Explainer;
use Usamamuneerchaudhary\Slipway\Support\RequiredChecks;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;

final class GateTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = Fixture::tempDir();
    }

    protected function tearDown(): void
    {
        Fixture::remove($this->dir);
    }

    private function config(array $overrides = []): array
    {
        return Fixture::full(array_replace([
            'drivers' => ['github' => true, 'gitlab' => true, 'bitbucket' => true, 'circleci' => true],
            'gate' => 'CI passed',
        ], $overrides));
    }

    public function test_github_gate_needs_every_ci_job_and_fails_on_failure_or_cancellation(): void
    {
        $yaml = Fixture::compile($this->config())->files['github']->contents;
        $gate = substr($yaml, (int) strpos($yaml, "\n  gate:\n"), (int) strpos($yaml, "\n  deploy-staging:\n") - (int) strpos($yaml, "\n  gate:\n"));

        $this->assertStringContainsString("    name: CI passed\n", $gate);
        $this->assertStringContainsString("    needs:\n      - quality\n      - slipway-guard\n      - test\n      - build\n    if: always()\n", $gate);
        $this->assertStringContainsString("SLIPWAY_RESULTS: \${{ join(needs.*.result, ' ') }}", $gate);
        $this->assertStringContainsString('failure|cancelled)', $gate);
        $this->assertStringNotContainsString('actions/checkout', $gate);
        $this->assertStringNotContainsString('deploy-', $gate);
    }

    public function test_branch_protection_only_needs_the_gate(): void
    {
        $pipeline = Fixture::compile($this->config())->pipeline;

        $this->assertSame(['CI passed'], RequiredChecks::github($pipeline));
    }

    public function test_gate_true_uses_the_default_name(): void
    {
        $pipeline = Fixture::compile(Fixture::minimal(['gate' => true]))->pipeline;

        $this->assertSame(['CI passed'], RequiredChecks::github($pipeline));
    }

    public function test_other_providers_run_the_gate_after_ci_and_before_deploys(): void
    {
        $files = Fixture::compile($this->config())->files;

        $this->assertStringContainsString("stages:\n  - quality\n  - test\n  - build\n  - gate\n  - deploy-staging\n", $files['gitlab']->contents);
        $this->assertStringContainsString("gate:\n  stage: gate\n  image: alpine:3.22\n", $files['gitlab']->contents);
        $this->assertStringContainsString("    GIT_STRATEGY: none\n", substr($files['gitlab']->contents, (int) strpos($files['gitlab']->contents, "\ngate:\n")));
        $this->assertStringContainsString("name: CI passed\n", $files['bitbucket']->contents);
        $this->assertStringContainsString("      - gate:\n          requires:\n            - quality\n", $files['circleci']->contents);
    }

    public function test_a_stage_named_gate_is_reserved_while_the_gate_is_on(): void
    {
        $this->expectException(ConfigException::class);
        $this->expectExceptionMessage('stages.gate: the stage name "gate" is used by the gate job');

        Fixture::compile(Fixture::minimal(['gate' => true, 'stages' => ['gate' => ['pest']]]));
    }

    public function test_explain_describes_the_gate(): void
    {
        $text = implode("\n", Explainer::explain(Fixture::compile(Fixture::minimal(['gate' => true]))));

        $this->assertStringContainsString("Stage 2: gate\n  * CI passed\n      fails if any of 2 jobs failed or was cancelled", $text);
    }

    public function test_compile_reports_check_names_that_branch_protection_may_still_require(): void
    {
        $compiler = Fixture::compiler();
        $before = Fixture::minimal(['stages' => ['quality' => ['pint', 'larastan'], 'test' => ['pest']]]);
        $compiler->write($compiler->compile($before), $this->dir);

        $split = Fixture::minimal(['stages' => ['quality' => ['parallel' => true, 'steps' => ['pint', 'larastan']], 'test' => ['pest']]]);
        $changes = $compiler->checkNameChanges($compiler->compile($split), $this->dir);

        $this->assertSame(['removed' => ['Quality'], 'added' => ['Quality: Pint', 'Quality: Larastan']], $changes);
        $this->assertNull($compiler->checkNameChanges($compiler->compile($before), $this->dir));
    }

    public function test_check_names_are_read_back_from_a_generated_workflow(): void
    {
        $yaml = Fixture::compile(Fixture::minimal([
            'php' => ['8.3', '8.4'],
            'stages' => ['quality' => ['pint'], 'test' => ['matrix' => true, 'steps' => ['pest' => ['shards' => 2]]]],
        ]))->files['github']->contents;

        $this->assertSame(
            ['Quality', 'Slipway: pipeline drift check', 'Test (PHP 8.3, 1/2)', 'Test (PHP 8.3, 2/2)', 'Test (PHP 8.4, 1/2)', 'Test (PHP 8.4, 2/2)'],
            RequiredChecks::fromWorkflow($yaml)
        );
    }
}
