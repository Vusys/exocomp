<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Console;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * A function `locate` finds is addressable by its name in every command that takes an address,
 * global or namespaced, by the same name `calls-from` gives it. The issue's from-scratch
 * reproduction (#167), where `show`, `callers-of` and `references-to` said "nothing is declared".
 */
final class FunctionAddressTest extends TestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::withFiles([
            'composer.json' => '{"name":"x/rpf","autoload":{"psr-4":{"App\\\\":"app/"},"files":["app/Misc/Functions.php"]}}',
            'vendor/composer/autoload_psr4.php' => <<<'PHP'
                <?php
                $vendorDir = dirname(__DIR__);
                $baseDir = dirname($vendorDir);
                return array('App\\' => array($baseDir . '/app'));
                PHP,
            'app/Misc/Functions.php' => <<<'PHP'
                <?php

                if (!function_exists('guarded_helper')) {
                    function guarded_helper($text)
                    {
                        return $text;
                    }
                }

                function plain_helper($text)
                {
                    return $text;
                }
                PHP,
            'app/Page.php' => <<<'PHP'
                <?php
                namespace App;
                class Page
                {
                    public function render(string $s): string
                    {
                        return guarded_helper($s) . plain_helper($s);
                    }
                }
                PHP,
            'app/Console/Troubleshooter.php' => <<<'PHP'
                <?php
                namespace App\Console;

                function ip_in_range($ip)
                {
                    return true;
                }

                class Troubleshooter
                {
                    public function handle(): bool
                    {
                        return ip_in_range('127.0.0.1') && \App\Console\ip_in_range('::1');
                    }
                }
                PHP,
        ]);
    }

    protected function tearDown(): void
    {
        $this->project->destroy();
    }

    public function test_show_finds_a_global_and_a_namespaced_function_by_name(): void
    {
        $plain = $this->exocomp(['show', 'plain_helper', '--json']);

        $this->assertSame(0, $plain->exitCode, $plain->errors);
        $this->assertSame([['app/Misc/Functions.php', 10, 'plain_helper']], $this->declarations($plain));

        $namespaced = $this->exocomp(['show', 'App\Console\ip_in_range', '--json']);

        $this->assertSame(0, $namespaced->exitCode, $namespaced->errors);
        $this->assertSame([['app/Console/Troubleshooter.php', 4, 'App\Console\ip_in_range']], $this->declarations($namespaced));
    }

    public function test_show_with_scan_finds_a_function_beside_a_class(): void
    {
        $run = $this->exocomp(['show', 'App\Console\ip_in_range', '--scan', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
    }

    public function test_callers_of_a_function_lists_the_methods_that_call_it(): void
    {
        foreach (['plain_helper', 'guarded_helper', '\guarded_helper'] as $function) {
            $run = $this->exocomp(['callers-of', $function, '--json']);

            $this->assertSame(0, $run->exitCode, $function.': '.$run->errors);
            $this->assertSame([['app/Page.php', 7, 'App\Page::render', 'resolved']], $this->sites($run), $function);
        }
    }

    public function test_references_to_a_function_lists_its_declaration_and_calls(): void
    {
        $run = $this->exocomp(['references-to', 'plain_helper', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([
            ['app/Misc/Functions.php', 10, 'declaration', 'resolved'],
            ['app/Page.php', 7, 'function call', 'resolved'],
        ], $this->kinds($run));
    }

    public function test_a_namespaced_function_answers_to_the_name_calls_from_gives_it(): void
    {
        $calls = $this->exocomp(['calls-from', 'App\Console\Troubleshooter::handle', '--json']);

        $this->assertSame(['App\Console\ip_in_range', 'App\Console\ip_in_range'], array_column($this->records($calls), 'fqn'));

        $callers = $this->exocomp(['callers-of', 'App\Console\ip_in_range', '--json']);

        $this->assertSame(0, $callers->exitCode, $callers->errors);
        $this->assertSame([['app/Console/Troubleshooter.php', 13, 'App\Console\Troubleshooter::handle', 'resolved']], $this->sites($callers));

        $references = $this->exocomp(['references-to', 'App\Console\ip_in_range', '--json']);

        $this->assertSame(0, $references->exitCode, $references->errors);
        $this->assertSame([
            ['app/Console/Troubleshooter.php', 4, 'declaration', 'resolved'],
            ['app/Console/Troubleshooter.php', 13, 'function call', 'resolved'],
            ['app/Console/Troubleshooter.php', 13, 'function call', 'resolved'],
        ], $this->kinds($references));
    }

    public function test_a_global_function_is_not_its_namespaced_namesake(): void
    {
        // `plain_helper()` in `namespace App` falls back to the global function because no
        // `App\plain_helper` exists; a function that does not exist is still not declared.
        $run = $this->exocomp(['callers-of', 'App\plain_helper', '--json']);

        $this->assertSame(1, $run->exitCode);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function exocomp(array $arguments): Run
    {
        return Cli::run([...$arguments, '--project', $this->project->root]);
    }

    /**
     * @return list<array<mixed>>
     */
    private function records(Run $run): array
    {
        return array_values(array_filter(
            array_map(static fn (string $line): mixed => json_decode($line, true), $run->lines()),
            static fn (mixed $record): bool => is_array($record) && isset($record['line']),
        ));
    }

    /**
     * @return list<array{mixed, mixed, mixed}>
     */
    private function declarations(Run $run): array
    {
        return array_map(static fn (array $record): array => [$record['file'], $record['line'], $record['fqn']], $this->records($run));
    }

    /**
     * @return list<array{mixed, mixed, mixed, mixed}>
     */
    private function sites(Run $run): array
    {
        return array_map(static fn (array $record): array => [$record['file'], $record['line'], $record['fqn'], $record['confidence']], $this->records($run));
    }

    /**
     * @return list<array{mixed, mixed, mixed, mixed}>
     */
    private function kinds(Run $run): array
    {
        return array_map(static fn (array $record): array => [$record['file'], $record['line'], $record['kind'], $record['confidence']], $this->records($run));
    }
}
