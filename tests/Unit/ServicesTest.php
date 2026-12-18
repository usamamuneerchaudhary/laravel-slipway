<?php

declare(strict_types=1);

namespace Usamamuneerchaudhary\Slipway\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Usamamuneerchaudhary\Slipway\Config\ConfigException;
use Usamamuneerchaudhary\Slipway\Local\LocalPipelineScript;
use Usamamuneerchaudhary\Slipway\Model\Job;
use Usamamuneerchaudhary\Slipway\Steps\Pest;
use Usamamuneerchaudhary\Slipway\Tests\Support\Fixture;

final class ServicesTest extends TestCase
{
    /** @return array<string,Job> */
    private function jobs(array $config): array
    {
        $jobs = [];
        foreach (Fixture::compile($config)->pipeline->jobs as $job) {
            $jobs[$job->id] = $job;
        }

        return $jobs;
    }

    public function test_services_on_an_inline_step_only_reach_that_steps_job(): void
    {
        $jobs = $this->jobs(Fixture::minimal(['stages' => ['ci' => ['parallel' => true, 'steps' => [
            'pint',
            ['run' => 'php artisan test', 'name' => 'Tests', 'services' => ['mysql']],
        ]]]]));

        $this->assertSame([], $jobs['ci-pint']->services);
        $this->assertSame(['mysql'], array_map(static fn ($s): string => $s->name, $jobs['ci-tests']->services));
    }

    public function test_a_version_changes_the_image_tag(): void
    {
        $yaml = Fixture::compile(Fixture::minimal([
            'stages' => ['test' => ['pest' => ['services' => ['mysql' => ['version' => '8.0'], 'redis']]]],
        ]))->files['github']->contents;

        $this->assertStringContainsString('image: mysql:8.0', $yaml);
        $this->assertStringContainsString('image: redis:7', $yaml);
    }

    public function test_top_level_service_options_apply_everywhere_and_a_step_can_override_them(): void
    {
        $jobs = $this->jobs(Fixture::minimal([
            'services' => ['mysql' => ['version' => '8.0', 'tmpfs' => true]],
            'stages' => [
                'a' => ['pest' => ['services' => ['mysql']]],
                'b' => [['run' => 'php artisan test', 'services' => ['mysql' => ['image' => 'mariadb:11']]]],
            ],
        ]));

        $this->assertSame('mysql:8.0', $jobs['a']->services[0]->image);
        $this->assertTrue($jobs['a']->services[0]->tmpfs);
        $this->assertSame('mariadb:11', $jobs['b']->services[0]->image);
        $this->assertTrue($jobs['b']->services[0]->tmpfs);
    }

    public function test_tmpfs_keeps_the_health_check(): void
    {
        $yaml = Fixture::compile(Fixture::minimal([
            'stages' => ['test' => ['pest' => ['services' => ['mysql' => ['tmpfs' => true]]]]],
        ]))->files['github']->contents;

        $this->assertStringContainsString(
            'options: "--health-cmd=\"mysqladmin ping -h 127.0.0.1 -uroot -ppassword\" --health-interval=10s --health-timeout=5s --health-retries=10 --tmpfs /var/lib/mysql"',
            $yaml
        );
    }

    public function test_tmpfs_is_a_warning_on_providers_that_cannot_mount_it(): void
    {
        $result = Fixture::compile(Fixture::minimal([
            'drivers' => ['github' => true, 'gitlab' => true],
            'stages' => ['test' => ['pest' => ['services' => ['postgres' => ['tmpfs' => true]]]]],
        ]));

        $this->assertContains('Service [postgres] with tmpfs: only GitHub Actions and local runs can mount its data directory in memory. gitlab start it without tmpfs.', $result->warnings);
    }

    public function test_local_runs_mount_tmpfs_too(): void
    {
        $pipeline = Fixture::compile(Fixture::minimal([
            'stages' => ['test' => ['pest' => ['services' => ['mysql' => ['tmpfs' => true]]]]],
        ]))->pipeline;

        $script = (new LocalPipelineScript())->generate($pipeline, 'github', ['options' => [], 'raw' => []]);

        $this->assertStringContainsString("--tmpfs '/var/lib/mysql' 'mysql:8.4'", $script);
    }

    public function test_invalid_service_options_are_reported_with_their_path(): void
    {
        try {
            Fixture::compile(Fixture::minimal([
                'services' => ['mysql' => ['version' => '8.0', 'image' => 'mysql:8']],
                'stages' => ['test' => ['steps' => ['pest'], 'services' => ['redis' => ['memory' => '1g']]]],
            ]));
            $this->fail('expected invalid service options to be rejected');
        } catch (ConfigException $e) {
            $errors = implode("\n", $e->errors);
        }

        $this->assertStringContainsString('services: mysql: set version or image, not both.', $errors);
        $this->assertStringContainsString('stages.test.services: redis: unknown option [memory]; allowed: version, image, tmpfs.', $errors);
    }

    public function test_pest_accepts_services_as_a_map(): void
    {
        $contribution = (new Pest())->contribute(['services' => ['mysql' => ['version' => '8.0'], 'redis' => true]]);

        $this->assertSame(['mysql', 'redis'], $contribution->services);
        $this->assertSame(['mysql' => ['version' => '8.0']], $contribution->serviceOptions);
    }
}
