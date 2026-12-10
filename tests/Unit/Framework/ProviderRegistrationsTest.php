<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Framework;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * What a package's service provider hands the framework is part of the application: the
 * migrations `loadMigrationsFrom()` adds (#154), the config `mergeConfigFrom()` merges (#155),
 * the views `loadViewsFrom()` adds (#162) and the middleware aliases `aliasMiddleware()`
 * registers (#159). A path that has to be run to be known is reported, never guessed.
 */
final class ProviderRegistrationsTest extends TestCase
{
    private const string FRAMEWORK = 'vendor/laravel/framework/src/Illuminate/';

    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->destroy();
    }

    public function test_a_migration_directory_a_provider_loads_is_replayed(): void
    {
        $this->project([
            'app/Models/Order.php' => "<?php\nnamespace App\\Models;\nuse Illuminate\\Database\\Eloquent\\Model;\nclass Order extends Model {}\n",
            'database/migrations/2024_01_01_000000_create_users_table.php' => $this->migration('users', '$table->id(); $table->string(\'email\');'),
            'packages/Shop/src/Database/Migrations/2024_01_01_000000_create_orders_table.php' => $this->migration('orders', '$table->id(); $table->string(\'status\'); $table->timestamps();'),
            'packages/Shop/src/Providers/ShopServiceProvider.php' => $this->provider('$this->loadMigrationsFrom(__DIR__.\'/../Database/Migrations\');'),
        ]);

        $schema = $this->exocomp(['schema', 'orders', '--json']);

        $this->assertSame(0, $schema->exitCode, $schema->errors);
        $this->assertSame(
            [['packages/Shop/src/Database/Migrations/2024_01_01_000000_create_orders_table.php', 'id'], ['packages/Shop/src/Database/Migrations/2024_01_01_000000_create_orders_table.php', 'status'], ['packages/Shop/src/Database/Migrations/2024_01_01_000000_create_orders_table.php', 'created_at'], ['packages/Shop/src/Database/Migrations/2024_01_01_000000_create_orders_table.php', 'updated_at']],
            array_map(static fn (array $record): array => [$record['file'], $record['column']], array_values(array_filter($this->records($schema), static fn (array $record): bool => $record['kind'] === 'column'))),
        );

        $tables = $this->exocomp(['schema', '--json']);

        $this->assertSame(['orders', 'users'], array_column($this->records($tables), 'table'));

        $model = $this->records($this->exocomp(['model', 'App\Models\Order', '--only', 'attribute', '--json']));

        $this->assertSame([['table', 'orders', 'derived from the class name, and the migrations do create this table']], array_map(static fn (array $record): array => [$record['name'], $record['value'], $record['note']], $model));
    }

    public function test_a_computed_migration_path_is_reported_not_guessed(): void
    {
        $this->project([
            'app/Models/Order.php' => "<?php\nnamespace App\\Models;\nuse Illuminate\\Database\\Eloquent\\Model;\nclass Order extends Model {}\n",
            'database/migrations/2024_01_01_000000_create_users_table.php' => $this->migration('users', '$table->id();'),
            'packages/Shop/src/Providers/ShopServiceProvider.php' => $this->provider('$this->loadMigrationsFrom($this->migrationPath());'),
        ]);

        $schema = $this->exocomp(['schema', 'orders', '--json']);

        $this->assertSame(1, $schema->exitCode);
        $this->assertStringContainsString('1 loadMigrationsFrom() call in service providers could not be followed', $schema->errors.$schema->output);
    }

    public function test_config_a_provider_merges_is_defined_under_its_key(): void
    {
        $this->project([
            'config/app.php' => "<?php\nreturn [\n    'name' => 'Demo',\n];\n",
            'app/Services/PriceHistory.php' => "<?php\nnamespace App\\Services;\nclass PriceHistory\n{\n    public function days(): int\n    {\n        return config('pricing.lookback_days');\n    }\n}\n",
            'packages/Shop/src/Config/pricing.php' => "<?php\nreturn [\n    'lookback_days' => 30,\n];\n",
            'packages/Shop/src/Providers/ShopServiceProvider.php' => $this->provider('$this->mergeConfigFrom(dirname(__DIR__).\'/Config/pricing.php\', \'pricing\');', 'register'),
        ]);

        $config = $this->exocomp(['config', 'pricing.lookback_days', '--json']);

        $this->assertSame(0, $config->exitCode, $config->errors);
        $this->assertSame(
            [
                ['packages/Shop/src/Config/pricing.php', 2, 'definition', 'array of 1', 'merged by Acme\Shop\Providers\ShopServiceProvider'],
                ['packages/Shop/src/Config/pricing.php', 3, 'definition', '30', 'merged by Acme\Shop\Providers\ShopServiceProvider'],
                ['app/Services/PriceHistory.php', 7, 'config()', null, null],
            ],
            array_map(static fn (array $record): array => [$record['file'], $record['line'], $record['kind'], $record['value'], $record['note'] ?? null], $this->records($config)),
        );

        $this->assertSame(0, $this->exocomp(['config', 'pricing', '--defined'])->exitCode);
    }

    public function test_the_application_config_file_wins_over_a_merged_one(): void
    {
        $this->project([
            'config/pricing.php' => "<?php\nreturn [\n    'lookback_days' => 7,\n];\n",
            'packages/Shop/src/Config/pricing.php' => "<?php\nreturn [\n    'lookback_days' => 30,\n    'currency' => 'GBP',\n];\n",
            'packages/Shop/src/Providers/ShopServiceProvider.php' => $this->provider('$this->mergeConfigFrom(__DIR__.\'/../Config/pricing.php\', \'pricing\');', 'register'),
        ]);

        $config = $this->exocomp(['config', 'pricing', '--defined', '--json']);

        $this->assertSame(
            [
                ['config/pricing.php', 'pricing.lookback_days', null],
                ['packages/Shop/src/Config/pricing.php', 'pricing', 'merged by Acme\Shop\Providers\ShopServiceProvider'],
                ['packages/Shop/src/Config/pricing.php', 'pricing.lookback_days', 'merged by Acme\Shop\Providers\ShopServiceProvider; config/pricing.php:3 sets it, and wins'],
                ['packages/Shop/src/Config/pricing.php', 'pricing.currency', 'merged by Acme\Shop\Providers\ShopServiceProvider'],
            ],
            array_map(static fn (array $record): array => [$record['file'], $record['key'], $record['note'] ?? null], $this->records($config)),
        );
    }

    public function test_a_view_directory_a_provider_loads_is_searched(): void
    {
        $this->project([
            'packages/Shop/src/Helpers/ProductType.php' => "<?php\nnamespace Acme\\Shop\\Helpers;\nclass ProductType\n{\n    public static function hasVariants(string \$type): bool\n    {\n        return \$type === 'configurable';\n    }\n}\n",
            'packages/Shop/src/Providers/ShopServiceProvider.php' => $this->provider('$this->loadViewsFrom(__DIR__.\'/../Resources/views\', \'shop\');'),
            'packages/Shop/src/Resources/views/product.blade.php' => "@if (Acme\\Shop\\Helpers\\ProductType::hasVariants(\$product->type))\n    <p>Choose an option</p>\n@endif\n",
            'resources/views/home.blade.php' => "@if (Acme\\Shop\\Helpers\\ProductType::hasVariants(\$type))\n    <p>Variants</p>\n@endif\n",
        ]);

        $references = $this->exocomp(['references-to', 'Acme\Shop\Helpers\ProductType::hasVariants', '--json']);

        $this->assertSame(0, $references->exitCode, $references->errors);
        $this->assertSame(
            [['packages/Shop/src/Helpers/ProductType.php', 5, 'resolved'], ['packages/Shop/src/Resources/views/product.blade.php', 1, 'inferred'], ['resources/views/home.blade.php', 1, 'inferred']],
            array_map(static fn (array $record): array => [$record['file'], $record['line'], $record['confidence']], $this->records($references)),
        );
    }

    public function test_a_middleware_alias_a_provider_registers_is_followed(): void
    {
        $this->project([
            'app/Http/Controllers/DashboardController.php' => "<?php\nnamespace App\\Http\\Controllers;\nclass DashboardController\n{\n    public function index(): string\n    {\n        return 'ok';\n    }\n}\n",
            'app/Http/Middleware/AdminOnly.php' => "<?php\nnamespace App\\Http\\Middleware;\nuse App\\Services\\AuditLog;\nclass AdminOnly\n{\n    public function handle(\$request, \\Closure \$next)\n    {\n        AuditLog::record('admin');\n        return \$next(\$request);\n    }\n}\n",
            'app/Services/AuditLog.php' => "<?php\nnamespace App\\Services;\nclass AuditLog\n{\n    public static function record(string \$what): void\n    {\n    }\n}\n",
            'app/Providers/AdminServiceProvider.php' => "<?php\nnamespace App\\Providers;\nuse App\\Http\\Middleware\\AdminOnly;\nuse Illuminate\\Routing\\Router;\nuse Illuminate\\Support\\ServiceProvider;\nclass AdminServiceProvider extends ServiceProvider\n{\n    public function boot(Router \$router): void\n    {\n        \$router->aliasMiddleware('admin', AdminOnly::class);\n    }\n}\n",
            'exocomp-routes.json' => '[{"domain":null,"method":"GET|HEAD","uri":"dashboard","name":null,"action":"App\\\\Http\\\\Controllers\\\\DashboardController@index","middleware":["admin"]}]',
            'routes/web.php' => "<?php\nuse App\\Http\\Controllers\\DashboardController;\nuse Illuminate\\Support\\Facades\\Route;\nRoute::middleware('admin')->get('/dashboard', [DashboardController::class, 'index']);\n",
        ]);

        $reaches = $this->exocomp(['reaches', 'route:GET /dashboard', 'App\Services\AuditLog::record', '--json']);

        $this->assertSame(0, $reaches->exitCode, $reaches->output);
        $this->assertSame(
            [['middleware', 'App\Http\Middleware\AdminOnly::handle'], ['static call', 'App\Services\AuditLog::record']],
            array_map(static fn (array $record): array => [$record['kind'], $record['fqn']], $this->records($reaches)),
        );
    }

    public function test_a_middleware_nothing_declares_leaves_the_walk_incomplete(): void
    {
        $this->project([
            'app/Http/Controllers/DashboardController.php' => "<?php\nnamespace App\\Http\\Controllers;\nclass DashboardController\n{\n    public function index(): string\n    {\n        return 'ok';\n    }\n}\n",
            'app/Services/AuditLog.php' => "<?php\nnamespace App\\Services;\nclass AuditLog\n{\n    public static function record(string \$what): void\n    {\n    }\n}\n",
            'exocomp-routes.json' => '[{"domain":null,"method":"GET|HEAD","uri":"dashboard","name":null,"action":"App\\\\Http\\\\Controllers\\\\DashboardController@index","middleware":["admin"]}]',
        ]);

        $reaches = $this->exocomp(['reaches', 'route:GET /dashboard', 'App\Services\AuditLog::record', '--json']);

        $this->assertSame(3, $reaches->exitCode, $reaches->output);
        $this->assertSame(['found' => false, 'complete' => false], array_intersect_key((array) json_decode($reaches->lines()[0], true), ['found' => 0, 'complete' => 0]));
    }

    /**
     * @param  array<string, string>  $files
     */
    private function project(array $files): void
    {
        $this->project = TemporaryProject::withFiles([
            'artisan' => '',
            'bootstrap/providers.php' => "<?php\nreturn [];\n",
            'composer.json' => '{"name":"x/repro","require":{"laravel/framework":"^12.0"},"autoload":{"psr-4":{"App\\\\":"app/","Acme\\\\Shop\\\\":"packages/Shop/src"}}}',
            'vendor/composer/autoload_psr4.php' => <<<'PHP'
                <?php
                $vendorDir = dirname(__DIR__);
                $baseDir = dirname($vendorDir);
                return array(
                    'App\\' => array($baseDir . '/app'),
                    'Acme\\Shop\\' => array($baseDir . '/packages/Shop/src'),
                    'Illuminate\\' => array($vendorDir . '/laravel/framework/src/Illuminate'),
                );
                PHP,
            self::FRAMEWORK.'Database/Eloquent/Model.php' => "<?php\nnamespace Illuminate\\Database\\Eloquent;\nabstract class Model {}\n",
            self::FRAMEWORK.'Support/ServiceProvider.php' => "<?php\nnamespace Illuminate\\Support;\nabstract class ServiceProvider {}\n",
            self::FRAMEWORK.'Routing/Router.php' => "<?php\nnamespace Illuminate\\Routing;\nclass Router\n{\n    public function aliasMiddleware(\$name, \$class) { return \$this; }\n}\n",
            ...$files,
        ]);
    }

    private function provider(string $statement, string $method = 'boot'): string
    {
        return <<<PHP
            <?php
            namespace Acme\\Shop\\Providers;
            use Illuminate\\Support\\ServiceProvider;
            class ShopServiceProvider extends ServiceProvider
            {
                public function {$method}(): void
                {
                    {$statement}
                }
            }
            PHP;
    }

    private function migration(string $table, string $columns): string
    {
        return <<<PHP
            <?php
            use Illuminate\\Database\\Migrations\\Migration;
            use Illuminate\\Database\\Schema\\Blueprint;
            use Illuminate\\Support\\Facades\\Schema;
            return new class extends Migration
            {
                public function up(): void
                {
                    Schema::create('{$table}', function (Blueprint \$table) {
                        {$columns}
                    });
                }
            };
            PHP;
    }

    /**
     * @param  list<string>  $arguments
     */
    private function exocomp(array $arguments): Run
    {
        return Cli::run([...$arguments, '--project', (string) $this->project?->root]);
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function records(Run $run): array
    {
        return array_values(array_filter(
            array_map(static fn (string $line): mixed => json_decode($line, true), $run->lines()),
            static fn (mixed $record): bool => is_array($record) && isset($record['file']),
        ));
    }
}
