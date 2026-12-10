<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Framework;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * A relation built on another relation, `return $this->logs()->where(…)`, is the relation it
 * narrows, with or without a return type (#146). Snipe-IT's `Asset::checkouts()` is one.
 */
final class DerivedRelationTest extends TestCase
{
    private const string FRAMEWORK = 'vendor/laravel/framework/src/Illuminate/Database/Eloquent/';

    private ?TemporaryProject $project = null;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::withFiles([
            'artisan' => '',
            'composer.json' => '{"name":"x/rprel","require":{"laravel/framework":"^12.0"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
            'vendor/composer/autoload_psr4.php' => "<?php\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\nreturn array(\n    'App\\\\' => array(\$baseDir . '/app'),\n    'Illuminate\\\\' => array(\$vendorDir . '/laravel/framework/src/Illuminate'),\n);\n",
            self::FRAMEWORK.'Model.php' => "<?php\nnamespace Illuminate\\Database\\Eloquent;\nuse Illuminate\\Database\\Eloquent\\Relations\\HasMany;\nabstract class Model\n{\n    public function hasMany(\$related, \$foreignKey = null): HasMany { return new HasMany(); }\n}\n",
            self::FRAMEWORK.'Relations/HasMany.php' => "<?php\nnamespace Illuminate\\Database\\Eloquent\\Relations;\nclass HasMany\n{\n    public function where(\$column, \$operator = null, \$value = null): static { return \$this; }\n}\n",
            'app/Models/Log.php' => "<?php\nnamespace App\\Models;\nuse Illuminate\\Database\\Eloquent\\Model;\nclass Log extends Model\n{\n}\n",
            'app/Models/Traits/Logged.php' => "<?php\nnamespace App\\Models\\Traits;\ntrait Logged\n{\n    public function journal()\n    {\n        return \$this->checkouts()->where('note', true);\n    }\n}\n",
            'app/Models/Asset.php' => <<<'PHP'
                <?php
                namespace App\Models;
                use App\Models\Traits\Logged;
                use Illuminate\Database\Eloquent\Model;
                use Illuminate\Database\Eloquent\Relations\HasMany;
                class Asset extends Model
                {
                    use Logged;

                    public function logs()
                    {
                        return $this->hasMany(Log::class, 'item_id');
                    }

                    public function checkouts()
                    {
                        return $this->logs()->where('action_type', 'checkout');
                    }

                    public function audits(): HasMany
                    {
                        return $this->logs()->where('action_type', 'audit');
                    }

                    public function label()
                    {
                        return $this->name()->upper();
                    }

                    public function inherited(): HasMany
                    {
                        return $this->somethingUnread()->where('x', 1);
                    }

                    /**
                     * @return Relation
                     */
                    public function documented()
                    {
                        return $this->somethingUnread()->where('x', 2);
                    }
                }
                PHP,
        ]);
    }

    protected function tearDown(): void
    {
        $this->project?->destroy();
    }

    public function test_a_relation_built_on_another_is_typed_as_that_relation(): void
    {
        $run = Cli::run(['model', 'App\Models\Asset', '--only', 'relation', '--json', '--project', (string) $this->project?->root]);

        $this->assertSame(0, $run->exitCode, $run->output);
        $this->assertSame(
            [
                ['logs', 10, 'hasMany  App\Models\Log', 'resolved', null, false],
                ['checkouts', 15, 'hasMany  App\Models\Log', 'inferred', 'built on logs()', false],
                ['audits', 20, 'hasMany  App\Models\Log', 'inferred', 'built on logs()', false],
                ['journal', 5, 'hasMany  App\Models\Log', 'inferred', 'built on checkouts()', false],
                ['inherited', 30, 'hasMany', 'inferred', 'derived from another relation, so the related class is not named in this method', true],
                ['documented', 38, 'relation', 'textual', 'its docblock says it returns Relation, but no relation it is built on could be read, so the related class is not read', true],
            ],
            array_map(static fn (array $record): array => [$record['name'], $record['line'], $record['value'], $record['confidence'], $record['note'] ?? null, $record['unresolved'] ?? false], $this->records($run)),
        );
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
