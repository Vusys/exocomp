<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Query;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * #169: `--extends`, `--implements` and `--uses-trait` hold for a class that inherits the
 * parent, interface or trait, as `instanceof` and `class_uses` through parents would, not only
 * for the class that declares it.
 */
final class InheritedClassPredicatesTest extends TestCase
{
    private TemporaryProject $project;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::withFiles([
            'composer.json' => '{"name":"acme/extends-repro","autoload":{"psr-4":{"App\\\\":"app/"}}}',
            'app/Drivers/Contract.php' => "<?php\n\nnamespace App\\Drivers;\n\ninterface Contract\n{\n}\n",
            'app/Drivers/Configurable.php' => "<?php\n\nnamespace App\\Drivers;\n\ninterface Configurable extends Contract\n{\n}\n",
            'app/Drivers/Helpers.php' => "<?php\n\nnamespace App\\Drivers;\n\ntrait Helpers\n{\n}\n",
            'app/Drivers/ReadsConfig.php' => "<?php\n\nnamespace App\\Drivers;\n\ntrait ReadsConfig\n{\n    use Helpers;\n}\n",
            'app/Drivers/BaseDriver.php' => "<?php\n\nnamespace App\\Drivers;\n\nclass BaseDriver implements Configurable\n{\n    use ReadsConfig;\n}\n",
            'app/Drivers/MiddleDriver.php' => "<?php\n\nnamespace App\\Drivers;\n\nclass MiddleDriver extends BaseDriver\n{\n    public function key(): string\n    {\n        return config('services.middle.key');\n    }\n}\n",
            'app/Drivers/LeafDriver.php' => "<?php\n\nnamespace App\\Drivers;\n\nclass LeafDriver extends MiddleDriver\n{\n    public function key(): string\n    {\n        return config('services.leaf.key');\n    }\n}\n",
            'app/Other.php' => "<?php\n\nnamespace App;\n\nclass Other\n{\n    public function key(): string\n    {\n        return config('services.other.key');\n    }\n}\n",
        ]);
    }

    protected function tearDown(): void
    {
        $this->project->destroy();
    }

    public function test_extends_matches_grandchildren(): void
    {
        $this->assertMatches(['--extends', 'App\Drivers\BaseDriver']);
        $this->assertMatches(['--extends', 'App\Drivers\Base*']);
    }

    public function test_implements_matches_classes_inheriting_the_interface(): void
    {
        $this->assertMatches(['--implements', 'App\Drivers\Configurable']);
        // Through the interface's own parent, as `instanceof Contract` would be true.
        $this->assertMatches(['--implements', 'App\Drivers\Contract']);
    }

    public function test_uses_trait_matches_classes_inheriting_the_trait(): void
    {
        $this->assertMatches(['--uses-trait', 'App\Drivers\ReadsConfig']);
        // Through the trait's own `use`.
        $this->assertMatches(['--uses-trait', 'App\Drivers\Helpers']);
    }

    public function test_an_interface_is_not_a_parent_and_a_parent_is_not_a_trait(): void
    {
        $this->assertMatches(['--extends', 'App\Drivers\Configurable'], []);
        $this->assertMatches(['--uses-trait', 'App\Drivers\BaseDriver'], []);
        $this->assertMatches(['--implements', 'App\Drivers\ReadsConfig'], []);
    }

    public function test_check_reports_every_inheriting_class(): void
    {
        $this->project->write('rules.json', (string) json_encode(['rules' => [[
            'id' => 'drivers-no-config',
            'message' => 'Drivers must not read config()',
            'pattern' => 'config($K)',
            'extends' => ['App\Drivers\BaseDriver'],
        ]]]));

        $run = Cli::inProject($this->project, ['check', $this->project->path('rules.json'), '--json']);

        $this->assertSame(1, $run->exitCode, $run->errors);
        $this->assertSame([['app/Drivers/LeafDriver.php', 9], ['app/Drivers/MiddleDriver.php', 9]], $this->sites($run));
    }

    /**
     * @param  list<string>  $predicate
     * @param  list<array{string, int}>  $expected
     */
    private function assertMatches(array $predicate, array $expected = [['app/Drivers/LeafDriver.php', 9], ['app/Drivers/MiddleDriver.php', 9]]): void
    {
        $run = Cli::inProject($this->project, ['query', 'config($K)', ...$predicate, '--json']);

        $this->assertSame($expected === [] ? 1 : 0, $run->exitCode, $run->errors);
        $this->assertSame($expected, $this->sites($run));
    }

    /**
     * @return list<array{mixed, mixed}>
     */
    private function sites(Run $run): array
    {
        $sites = [];

        foreach ($run->lines() as $line) {
            $record = json_decode($line, true);

            if (is_array($record) && isset($record['file'], $record['line'])) {
                $sites[] = [$record['file'], $record['line']];
            }
        }

        sort($sites);

        return $sites;
    }
}
