<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Console;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * #147: `overrides` on a trait method looks down into the classes that use the trait, directly,
 * through a parent or through another trait, and lists the ones that redeclare it.
 */
final class TraitOverridesTest extends TestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::withFiles([
            'composer.json' => '{"name":"x/rpto","autoload":{"psr-4":{"App\\\\":"app/"}}}',
            'artisan' => '',
            'vendor/composer/autoload_psr4.php' => "<?php\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\nreturn array('App\\\\' => array(\$baseDir . '/app'));\n",
            'app/Models/Traits/Searchable.php' => <<<'PHP'
                <?php
                namespace App\Models\Traits;
                trait Searchable
                {
                    public function search(string $term): array
                    {
                        return $this->extraSearch([$term]);
                    }

                    public function extraSearch(array $terms): array
                    {
                        return [];
                    }
                }
                PHP,
            'app/Models/Traits/FullTextSearchable.php' => <<<'PHP'
                <?php
                namespace App\Models\Traits;
                trait FullTextSearchable
                {
                    use Searchable;
                }
                PHP,
            'app/Models/Asset.php' => <<<'PHP'
                <?php
                namespace App\Models;
                use App\Models\Traits\Searchable;
                class Asset
                {
                    use Searchable;

                    public function extraSearch(array $terms): array
                    {
                        return ['asset'];
                    }
                }
                PHP,
            'app/Models/User.php' => <<<'PHP'
                <?php
                namespace App\Models;
                use App\Models\Traits\Searchable;
                class User
                {
                    use Searchable;
                }
                PHP,
            'app/Models/Admin.php' => <<<'PHP'
                <?php
                namespace App\Models;
                class Admin extends User
                {
                    public function extraSearch(array $terms): array
                    {
                        return ['admin'];
                    }
                }
                PHP,
            'app/Models/Licence.php' => <<<'PHP'
                <?php
                namespace App\Models;
                use App\Models\Traits\FullTextSearchable;
                class Licence
                {
                    use FullTextSearchable;

                    public function extraSearch(array $terms): array
                    {
                        return ['licence'];
                    }
                }
                PHP,
        ]);
    }

    protected function tearDown(): void
    {
        $this->project->destroy();
    }

    public function test_classes_using_the_trait_and_redeclaring_the_method_are_listed(): void
    {
        $run = Cli::inProject($this->project, ['overrides', 'App\Models\Traits\Searchable::extraSearch', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([
            ['App\Models\Admin::extraSearch', 'overrides it, in App\Models\Admin'],
            ['App\Models\Asset::extraSearch', 'overrides it, in App\Models\Asset'],
            ['App\Models\Licence::extraSearch', 'overrides it, in App\Models\Licence'],
            ['App\Models\Traits\Searchable::extraSearch', 'declared here'],
        ], $this->rows($run->lines()));
    }

    public function test_a_trait_using_the_trait_looks_up_to_it(): void
    {
        $run = Cli::inProject($this->project, ['overrides', 'App\Models\Traits\FullTextSearchable::extraSearch', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([
            ['App\Models\Licence::extraSearch', 'overrides it, in App\Models\Licence'],
            ['App\Models\Traits\Searchable::extraSearch', 'from trait App\Models\Traits\Searchable'],
        ], $this->rows($run->lines()));
    }

    /**
     * @param  list<string>  $lines
     * @return list<array{mixed, mixed}>
     */
    private function rows(array $lines): array
    {
        $rows = [];

        foreach ($lines as $line) {
            $record = json_decode($line, true);

            if (is_array($record) && isset($record['fqn'])) {
                $rows[] = [$record['fqn'], $record['relation']];
            }
        }

        sort($rows);

        return $rows;
    }
}
