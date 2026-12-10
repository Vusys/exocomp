<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Inference;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * A call on the result of a project helper, `core()->getCurrentChannel()`, is typed from the
 * helper's declared return type: native first, then its `@return`. The issue's from-scratch
 * reproduction (#153), where all three were "no declaration of it is indexed".
 */
final class FunctionReturnTypesTest extends TestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::withFiles([
            'artisan' => '',
            'composer.json' => '{"name":"x/rp41","require":{"laravel/framework":"^12.0"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
            'vendor/composer/autoload_psr4.php' => <<<'PHP'
                <?php
                $vendorDir = dirname(__DIR__);
                $baseDir = dirname($vendorDir);
                return array(
                    'App\\' => array($baseDir . '/app'),
                );
                PHP,
            'app/Support/Consumer.php' => <<<'PHP'
                <?php
                namespace App\Support;
                class Consumer
                {
                    public function run(): void
                    {
                        shop()->channel();
                        shop_typed()->channel();
                        shop_typed_guarded()->channel();
                    }
                }
                PHP,
            'app/Support/helpers.php' => <<<'PHP'
                <?php

                if (! function_exists('shop')) {
                    /**
                     * @return \App\Support\Shop
                     */
                    function shop()
                    {
                        return new \App\Support\Shop();
                    }
                }

                function shop_typed(): \App\Support\Shop
                {
                    return new \App\Support\Shop();
                }

                if (! function_exists('shop_typed_guarded')) {
                    function shop_typed_guarded(): \App\Support\Shop
                    {
                        return new \App\Support\Shop();
                    }
                }
                PHP,
            'app/Support/Shop.php' => <<<'PHP'
                <?php
                namespace App\Support;
                class Shop
                {
                    public function channel(): string
                    {
                        return 'default';
                    }
                }
                PHP,
        ]);
    }

    protected function tearDown(): void
    {
        $this->project->destroy();
    }

    public function test_a_call_on_a_helpers_result_is_typed_from_its_return_type(): void
    {
        $run = $this->exocomp(['calls-from', 'App\Support\Consumer::run', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([
            [7, 'App\Support\Shop::channel', 'inferred'],
            [7, 'shop', 'resolved'],
            [8, 'App\Support\Shop::channel', 'resolved'],
            [8, 'shop_typed', 'resolved'],
            [9, 'App\Support\Shop::channel', 'resolved'],
            [9, 'shop_typed_guarded', 'resolved'],
        ], $this->calls($run));
    }

    public function test_callers_of_the_method_include_calls_on_a_helpers_result(): void
    {
        $run = $this->exocomp(['callers-of', 'App\Support\Shop::channel', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([['app/Support/Consumer.php', 'App\Support\Consumer::run']], array_map(
            static fn (array $record): array => [$record['file'], $record['fqn']],
            $this->records($run),
        ));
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
    private function calls(Run $run): array
    {
        $calls = array_map(static fn (array $record): array => [$record['line'], $record['fqn'], $record['confidence']], $this->records($run));
        sort($calls);

        return $calls;
    }
}
