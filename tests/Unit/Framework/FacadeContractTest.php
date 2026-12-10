<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Framework;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * A facade whose accessor names an interface runs whatever the container binds that interface
 * to, as `Gate` runs `Illuminate\Auth\Access\Gate` behind `GateContract::class` (#149). The
 * interface's method has no body, so it is never the answer to what runs.
 */
final class FacadeContractTest extends TestCase
{
    private const string PROVIDER = <<<'PHP'
        <?php
        namespace App\Providers;
        use App\Contracts\Reporter;
        use App\Services\CsvReporter;
        use Illuminate\Support\ServiceProvider;
        class AppServiceProvider extends ServiceProvider
        {
            public function register(): void
            {
                $this->app->singleton(Reporter::class, CsvReporter::class);
            }
        }
        PHP;

    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->destroy();
    }

    public function test_a_facade_naming_a_bound_interface_runs_the_bound_class(): void
    {
        $this->project(self::PROVIDER);

        $run = Cli::inProject($this->project(), ['facade', 'App\Facades\Reports::build', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([
            ['facade', 'App\Services\CsvReporter', 'app/Facades/Reports.php', 5, 'inferred', 'bound to "App\Contracts\Reporter" in App\Providers\AppServiceProvider'],
            ['method', 'App\Services\CsvReporter::build', 'app/Services/CsvReporter.php', 6, 'inferred', null],
        ], $this->rows($run));

        // A call through the facade lands on the same class.
        $this->project()->write('app/Http/Home.php', "<?php\nnamespace App\\Http;\nuse App\\Facades\\Reports;\nclass Home\n{\n    public function show() { return Reports::build('x'); }\n}\n");
        $callers = Cli::inProject($this->project(), ['callers-of', 'App\Services\CsvReporter::build', '--json']);

        $this->assertSame(0, $callers->exitCode, $callers->errors);
        $this->assertSame([['App\Http\Home::show', 6, 'inferred']], array_map(
            static fn (array $record): array => [$record['fqn'], $record['line'], $record['confidence']],
            array_values(array_filter($this->records($callers), static fn (array $record): bool => isset($record['line']))),
        ));
    }

    public function test_a_facade_naming_an_unbound_interface_has_not_said_what_runs(): void
    {
        // No provider binds the interface.
        $this->project();

        $run = Cli::inProject($this->project(), ['facade', 'App\Facades\Reports::build', '--json']);
        $records = $this->records($run);

        $this->assertSame(3, $run->exitCode, $run->errors);
        $this->assertFalse($records[0]['found']);
        $this->assertFalse($records[0]['complete']);
        $this->assertSame([
            ['facade', 'App\Contracts\Reporter', 'app/Facades/Reports.php', 5, 'textual', 'App\Contracts\Reporter is an interface, and no service provider read binds it, so what runs is undecided'],
            ['method', 'App\Contracts\Reporter::build', 'app/Contracts/Reporter.php', 5, 'textual', 'declared on App\Contracts\Reporter, which is not what runs: what runs is whatever the container binds it to'],
        ], $this->rows($run));
        $this->assertTrue($records[2]['unresolved'] ?? false, 'the interface method is not what runs');

        $this->assertSame(3, Cli::inProject($this->project(), ['facade', 'App\Facades\Reports'])->exitCode);
    }

    private function project(?string $provider = null): TemporaryProject
    {
        if ($this->project instanceof TemporaryProject) {
            return $this->project;
        }

        $files = [
            'composer.json' => '{"name":"x/rpfc","require":{"laravel/framework":"^12.0"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
            'artisan' => '',
            'vendor/composer/autoload_psr4.php' => <<<'PHP'
                <?php
                $vendorDir = dirname(__DIR__);
                $baseDir = dirname($vendorDir);
                return array(
                    'App\\' => array($baseDir . '/app'),
                    'Illuminate\\' => array($vendorDir . '/laravel/framework/src/Illuminate'),
                );
                PHP,
            'vendor/laravel/framework/src/Illuminate/Support/Facades/Facade.php' => <<<'PHP'
                <?php
                namespace Illuminate\Support\Facades;
                abstract class Facade
                {
                    protected static function getFacadeAccessor() { return ''; }
                    public static function __callStatic($method, $args) { return null; }
                }
                PHP,
            'vendor/laravel/framework/src/Illuminate/Support/ServiceProvider.php' => <<<'PHP'
                <?php
                namespace Illuminate\Support;
                abstract class ServiceProvider
                {
                    protected $app;
                    public function register() {}
                }
                PHP,
            'bootstrap/providers.php' => "<?php\nreturn [\n    App\\Providers\\AppServiceProvider::class,\n];\n",
            'app/Contracts/Reporter.php' => <<<'PHP'
                <?php
                namespace App\Contracts;
                interface Reporter
                {
                    public function build(string $name): array;
                }
                PHP,
            'app/Services/CsvReporter.php' => <<<'PHP'
                <?php
                namespace App\Services;
                use App\Contracts\Reporter;
                class CsvReporter implements Reporter
                {
                    public function build(string $name): array
                    {
                        return [$name];
                    }
                }
                PHP,
            'app/Facades/Reports.php' => <<<'PHP'
                <?php
                namespace App\Facades;
                use App\Contracts\Reporter;
                use Illuminate\Support\Facades\Facade;
                class Reports extends Facade
                {
                    protected static function getFacadeAccessor()
                    {
                        return Reporter::class;
                    }
                }
                PHP,
        ];

        if ($provider !== null) {
            $files['app/Providers/AppServiceProvider.php'] = $provider;
        }

        return $this->project = TemporaryProject::withFiles($files);
    }

    /**
     * @return list<array{mixed, mixed, mixed, mixed, mixed, mixed}>
     */
    private function rows(Run $run): array
    {
        return array_map(
            static fn (array $record): array => [$record['kind'], $record['fqn'], $record['file'], $record['line'], $record['confidence'], $record['note'] ?? null],
            array_values(array_filter($this->records($run), static fn (array $record): bool => isset($record['kind']))),
        );
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function records(Run $run): array
    {
        return array_values(array_filter(
            array_map(static fn (string $line): mixed => json_decode($line, true), $run->lines()),
            is_array(...),
        ));
    }
}
