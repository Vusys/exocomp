<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Framework;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * An application provider that rebinds a key the framework binds wins, as the last registration
 * does in Laravel: Snipe-IT's `translator` is its `SnipeTranslator`, not the framework's
 * `Translator` (#150). Where more than one binding may win, each is listed and none is the answer.
 */
final class FacadeRebindTest extends TestCase
{
    private const string APP_PROVIDER = <<<'PHP'
        <?php
        namespace App\Providers;
        use App\Services\AppTranslator;
        use Illuminate\Translation\TranslationServiceProvider;
        class AppTranslationServiceProvider extends TranslationServiceProvider
        {
            public function register()
            {
                $this->app->singleton('translator', function ($app) {
                    return new AppTranslator();
                });
            }
        }
        PHP;

    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->destroy();
    }

    public function test_the_application_binding_replaces_the_framework_one(): void
    {
        $this->project(self::APP_PROVIDER);

        $get = $this->exocomp(['facade', 'Lang::get', '--json']);

        $this->assertSame(0, $get->exitCode, $get->errors);
        $this->assertSame([
            ['facade', 'App\Services\AppTranslator', 'vendor/laravel/framework/src/Illuminate/Support/Facades/Lang.php', 3, 'inferred', 'bound to "translator" in App\Providers\AppTranslationServiceProvider'],
            ['method', 'App\Services\AppTranslator::get', 'app/Services/AppTranslator.php', 6, 'inferred', null],
        ], $this->rows($get));

        // A method only the application's class declares, as Invoice Ninja's `NinjaTranslator::replace()`.
        $replace = $this->exocomp(['facade', 'Lang::replace', '--json']);

        $this->assertSame(0, $replace->exitCode, $replace->errors);
        $this->assertSame(['method', 'App\Services\AppTranslator::replace', 'app/Services/AppTranslator.php', 7, 'inferred', null], $this->rows($replace)[1]);

        // `bindings` lists both once the framework's provider is indexed, and says which one is
        // replaced.
        $bindings = $this->exocomp(['bindings', 'translator', '--json'], vendor: true);

        $this->assertSame(0, $bindings->exitCode, $bindings->errors);
        $this->assertSame([
            ['Illuminate\Translation\Translator', 'App\Providers\AppTranslationServiceProvider'],
            ['App\Services\AppTranslator', null],
        ], array_map(static fn (array $record): array => [$record['concrete'], $record['replaced_by']], $this->records($bindings, 'line')));

        // So does a container lookup by the key.
        $this->project()->write('app/Http/Home.php', "<?php\nnamespace App\\Http;\nclass Home\n{\n    public function show() { return app('translator')->get('x'); }\n}\n");
        $callers = $this->exocomp(['callers-of', 'App\Services\AppTranslator::get', '--json']);

        $this->assertSame(0, $callers->exitCode, $callers->errors);
        $this->assertSame(['App\Http\Home::show'], array_column($this->records($callers, 'line'), 'fqn'));
    }

    public function test_the_application_binding_wins_whether_or_not_the_framework_provider_is_registered(): void
    {
        $this->project(self::APP_PROVIDER);
        $this->project()->delete('config/app.php');

        $run = $this->exocomp(['facade', 'Lang::get', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame('App\Services\AppTranslator::get', $this->rows($run)[1][1]);
    }

    public function test_two_application_bindings_of_one_key_are_both_listed(): void
    {
        $this->project(self::APP_PROVIDER);
        $this->project()->write('app/Services/OtherTranslator.php', "<?php\nnamespace App\\Services;\nuse Illuminate\\Translation\\Translator;\nclass OtherTranslator extends Translator\n{\n    public function get(\$key) { return \$key; }\n}\n");
        $this->project()->write('app/Providers/OtherServiceProvider.php', <<<'PHP'
            <?php
            namespace App\Providers;
            use App\Services\OtherTranslator;
            use Illuminate\Support\ServiceProvider;
            class OtherServiceProvider extends ServiceProvider
            {
                public function register()
                {
                    $this->app->singleton('translator', fn () => new OtherTranslator());
                }
            }
            PHP);

        $run = $this->exocomp(['facade', 'Lang::get', '--json']);
        $records = $this->records($run);

        $this->assertSame(3, $run->exitCode, $run->errors);
        $this->assertFalse($records[0]['found']);
        $this->assertSame([
            ['facade', 'App\Services\AppTranslator', 'textual'],
            ['facade', 'App\Services\OtherTranslator', 'textual'],
            ['method', 'App\Services\AppTranslator::get', 'textual'],
            ['method', 'App\Services\OtherTranslator::get', 'textual'],
        ], array_map(static fn (array $row): array => [$row[0], $row[1], $row[4]], $this->rows($run)));
        $this->assertCount(2, array_filter($records, static fn (array $record): bool => ($record['unresolved'] ?? false) === true));
    }

    public function test_a_conditional_application_binding_leaves_the_framework_one_possible(): void
    {
        $this->project(str_replace(
            "\$this->app->singleton('translator', function (\$app) {\n            return new AppTranslator();\n        });",
            "if (config('app.custom_translator')) {\n            \$this->app->singleton('translator', function (\$app) {\n                return new AppTranslator();\n            });\n        }",
            self::APP_PROVIDER,
        ));

        // The framework's binding is the other candidate, so its provider has to be read.
        $run = $this->exocomp(['facade', 'Lang::get', '--json'], vendor: true);

        $this->assertSame(3, $run->exitCode, $run->errors);
        $this->assertSame(
            [['facade', 'App\Services\AppTranslator'], ['facade', 'Illuminate\Translation\Translator'], ['method', 'App\Services\AppTranslator::get'], ['method', 'Illuminate\Translation\Translator::get']],
            array_map(static fn (array $row): array => [$row[0], $row[1]], $this->rows($run)),
        );
    }

    private function project(?string $provider = null): TemporaryProject
    {
        if ($this->project instanceof TemporaryProject) {
            return $this->project;
        }

        $this->project = TemporaryProject::withFiles([
            'composer.json' => '{"name":"x/rpfr","require":{"laravel/framework":"^12.0"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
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
            'vendor/laravel/framework/src/Illuminate/Support/Facades/Lang.php' => <<<'PHP'
                <?php
                namespace Illuminate\Support\Facades;
                class Lang extends Facade
                {
                    protected static function getFacadeAccessor()
                    {
                        return 'translator';
                    }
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
            'vendor/laravel/framework/src/Illuminate/Translation/Translator.php' => <<<'PHP'
                <?php
                namespace Illuminate\Translation;
                class Translator
                {
                    public function get($key) { return $key; }
                }
                PHP,
            'vendor/laravel/framework/src/Illuminate/Translation/TranslationServiceProvider.php' => <<<'PHP'
                <?php
                namespace Illuminate\Translation;
                use Illuminate\Support\ServiceProvider;
                class TranslationServiceProvider extends ServiceProvider
                {
                    public function register()
                    {
                        $this->app->singleton('translator', function ($app) {
                            return new Translator();
                        });
                    }
                }
                PHP,
            'app/Services/AppTranslator.php' => <<<'PHP'
                <?php
                namespace App\Services;
                use Illuminate\Translation\Translator;
                class AppTranslator extends Translator
                {
                    public function get($key) { return strtoupper($key); }
                    public function replace($items, $locale = null) { return $items; }
                }
                PHP,
            'app/Providers/AppTranslationServiceProvider.php' => (string) $provider,
            'config/app.php' => "<?php\nreturn [\n    'providers' => [\n        App\\Providers\\AppTranslationServiceProvider::class,\n    ],\n];\n",
        ]);

        return $this->project;
    }

    /**
     * Only the source roots are indexed unless asked: the application provider extends a
     * framework provider, which is followed through Composer's autoload map (#128). The
     * framework's own provider is read only with dependencies indexed.
     *
     * @param  list<string>  $arguments
     */
    private function exocomp(array $arguments, bool $vendor = false): Run
    {
        if ($vendor) {
            Cli::inProject($this->project(), ['index', '--warm', '--vendor']);
        }

        return Cli::inProject($this->project(), $arguments);
    }

    /**
     * @return list<array{mixed, mixed, mixed, mixed, mixed, mixed}>
     */
    private function rows(Run $run): array
    {
        return array_map(
            static fn (array $record): array => [$record['kind'], $record['fqn'], $record['file'], $record['line'], $record['confidence'], $record['note'] ?? null],
            $this->records($run, 'kind'),
        );
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function records(Run $run, ?string $with = null): array
    {
        return array_values(array_filter(
            array_map(static fn (string $line): mixed => json_decode($line, true), $run->lines()),
            static fn (mixed $record): bool => is_array($record) && ($with === null || isset($record[$with])),
        ));
    }
}
