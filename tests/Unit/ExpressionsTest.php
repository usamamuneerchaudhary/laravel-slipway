<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Yaml\Yaml;
use Usamamuneerchaudhary\Slipway\Config\ConfigException;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;
use Usamamuneerchaudhary\Slipway\Tests\Support\ShellHarness;

/** `${{ }}` inside an inline command, on GitHub Actions. */
final class ExpressionsTest extends TestCase
{
    private function yaml(string $command, array $overrides = []): string
    {
        return Fixture::compile(Fixture::minimal(array_replace([
            'stages' => ['test' => ['shards' => 2, 'steps' => [['run' => $command, 'name' => 'Run']]]],
        ], $overrides)))->files['github']->contents;
    }

    private function error(string $command): string
    {
        try {
            $this->yaml($command);
        } catch (ConfigException $e) {
            return implode("\n", $e->errors);
        }

        $this->fail('expected the command to be rejected');
    }

    public function test_safe_values_move_into_env_and_are_read_as_variables(): void
    {
        $yaml = $this->yaml('vendor/bin/pest --shard=${{ matrix.shard }}/2 --log=${{ github.run_id }}');

        $this->assertStringContainsString("        env:\n          SLIPWAY_MATRIX_SHARD: \${{ matrix.shard }}\n          SLIPWAY_GITHUB_RUN_ID: \${{ github.run_id }}\n", $yaml);
        $this->assertStringContainsString('vendor/bin/pest --shard=${SLIPWAY_MATRIX_SHARD}/2 --log=${SLIPWAY_GITHUB_RUN_ID}', $yaml);
    }

    public function test_secrets_point_to_the_secrets_key(): void
    {
        $error = $this->error('deploy --token=${{ secrets.API_TOKEN }}');

        $this->assertStringContainsString('reads a secret through the expression "${{ secrets.API_TOKEN }}"', $error);
        $this->assertStringContainsString("Add 'API_TOKEN' to the step's \"secrets\" and read it as \$API_TOKEN.", $error);
    }

    public function test_values_a_pull_request_author_controls_stay_blocked(): void
    {
        foreach (['github.event.pull_request.title', 'github.head_ref'] as $expression) {
            $error = $this->error('echo ${{ ' . $expression . ' }}');

            $this->assertStringContainsString('script injection', $error);
            $this->assertStringContainsString("Put it in the stage \"env\"", $error);
        }
    }

    public function test_other_expressions_suggest_job_env_rather_than_secrets(): void
    {
        $error = $this->error('echo ${{ github.ref_name }}');

        $this->assertStringContainsString('Set it as a job variable in the stage "env"', $error);
        $this->assertStringContainsString('read $VALUE instead', $error);
        $this->assertStringNotContainsString('secret', $error);
    }

    public function test_other_providers_are_warned_that_they_do_not_evaluate_expressions(): void
    {
        $result = Fixture::compile(Fixture::minimal([
            'drivers' => ['github' => true, 'gitlab' => true],
            'stages' => ['test' => [['run' => 'echo ${{ github.sha }}', 'name' => 'Show']]],
        ]));

        $this->assertNotEmpty(array_filter($result->warnings, static fn (string $w): bool => str_contains($w, 'which only GitHub Actions evaluates. gitlab pass it')));
    }

    /** @return iterable<string,array{0:string,1:string}> */
    public static function quotedCommands(): iterable
    {
        yield 'unquoted' => ['echo ${{ github.sha }}', "abc123\n"];
        yield 'double quotes' => ['echo "it\'s ${{ github.sha }}"', "it's abc123\n"];
        yield 'single quotes' => ["echo 'a \${{ github.sha }} b'", "a abc123 b\n"];
        yield 'twice in single quotes' => ["echo '\${{ github.sha }}-\${{ github.sha }}'", "abc123-abc123\n"];
        yield 'after closed single quotes' => ["echo 'a' \${{ github.sha }}", "a abc123\n"];
        yield 'an escaped quote' => ['echo \\\' ${{ github.sha }}', "' abc123\n"];
        yield 'a quote in a comment' => ["# don't\necho \${{ github.sha }}", "abc123\n"];
        yield 'a nested shell' => ["sh -c 'echo \"\${{ github.sha }}\"'", "abc123\n"];
        yield 'quotes in a command substitution' => ["echo \"\$(printf %s '\${{ github.sha }}')\"", "abc123\n"];
        yield 'after a command substitution' => ["echo \"\$(printf %s 'a') \${{ github.sha }}\"", "a abc123\n"];
        yield 'a plain heredoc with a quote in it' => ["cat <<EOF\nit's \${{ github.sha }}\nEOF", "it's abc123\n"];
        yield 'after a quoted heredoc' => ["cat <<'EOF'\nit's\nEOF\necho \${{ github.sha }}", "it's\nabc123\n"];
    }

    #[DataProvider('quotedCommands')]
    public function test_a_moved_value_reaches_the_command_however_it_is_quoted(string $command, string $output): void
    {
        $steps = Yaml::parse($this->yaml($command))['jobs']['test']['steps'];
        $run = array_column($steps, 'run', 'name')['Run'];
        $shell = new ShellHarness();

        try {
            $result = $shell->run($run, ['SLIPWAY_GITHUB_SHA' => 'abc123']);
        } finally {
            $shell->cleanup();
        }

        $this->assertSame($output, $result['out'], $run);
    }

    public function test_an_expression_in_a_quoted_heredoc_is_rejected(): void
    {
        foreach (["cat <<'EOF'\nsha \${{ github.sha }}\nEOF", "cat <<-\"END\" > x\n\tsha \${{ github.sha }}\n\tEND"] as $command) {
            $this->assertStringContainsString('in a heredoc with a quoted delimiter', $this->error($command));
        }
    }
}
