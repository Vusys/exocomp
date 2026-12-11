<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Graph;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * A policy's abilities may be declared on a parent policy, as in Snipe-IT, where `AssetPolicy`
 * inherits `checkout()` from `CheckoutablePermissionsPolicy` (#151). An `authorize()` with no
 * ability lets Laravel guess it from the controller method, which is not followed but said.
 */
final class PolicyInheritanceTest extends TestCase
{
    private ?TemporaryProject $project = null;

    protected function setUp(): void
    {
        $this->project = TemporaryProject::withFiles([
            'artisan' => '',
            'composer.json' => '{"name":"x/rppi","autoload":{"psr-4":{"App\\\\":"app/"}}}',
            'vendor/composer/autoload_psr4.php' => "<?php\n\$vendorDir = dirname(__DIR__);\n\$baseDir = dirname(\$vendorDir);\nreturn array('App\\\\' => array(\$baseDir . '/app'));\n",
            'app/Models/Asset.php' => "<?php\nnamespace App\\Models;\nclass Asset\n{\n}\n",
            'app/Models/User.php' => "<?php\nnamespace App\\Models;\nclass User\n{\n}\n",
            'app/Policies/CheckoutablePolicy.php' => "<?php\nnamespace App\\Policies;\nuse App\\Models\\User;\nabstract class CheckoutablePolicy\n{\n    public function checkout(User \$user, \$item = null): bool\n    {\n        return true;\n    }\n}\n",
            'app/Policies/AssetPolicy.php' => "<?php\nnamespace App\\Policies;\nuse App\\Models\\Asset;\nuse App\\Models\\User;\nclass AssetPolicy extends CheckoutablePolicy\n{\n    public function audit(User \$user, ?Asset \$asset = null): bool\n    {\n        return true;\n    }\n\n    public function update(User \$user, ?Asset \$asset = null): bool\n    {\n        return true;\n    }\n}\n",
            'app/Http/Controllers/Controller.php' => "<?php\nnamespace App\\Http\\Controllers;\nabstract class Controller\n{\n    public function authorize(\$ability, \$arguments = []) {}\n}\n",
            'app/Http/Controllers/AssetController.php' => "<?php\nnamespace App\\Http\\Controllers;\nuse App\\Models\\Asset;\nclass AssetController extends Controller\n{\n    public function checkout(Asset \$asset): void\n    {\n        \$this->authorize('checkout', \$asset);\n    }\n\n    public function audit(Asset \$asset): void\n    {\n        \$this->authorize('audit', \$asset);\n    }\n\n    public function edit(Asset \$asset): void\n    {\n        \$this->authorize(\$asset);\n    }\n}\n",
        ]);
    }

    protected function tearDown(): void
    {
        $this->project?->destroy();
    }

    public function test_a_policy_method_declared_on_the_policy_is_reached(): void
    {
        $run = $this->exocomp(['reaches', 'App\Http\Controllers\AssetController::audit', 'App\Policies\AssetPolicy::audit', '--json']);

        $this->assertSame(0, $run->exitCode, $run->output);
        $this->assertSame([['authorizes', 'App\Policies\AssetPolicy::audit', 13]], $this->steps($run));
    }

    public function test_a_policy_method_inherited_from_a_parent_policy_is_reached(): void
    {
        $run = $this->exocomp(['reaches', 'App\Http\Controllers\AssetController::checkout', 'App\Policies\CheckoutablePolicy::checkout', '--json']);

        $this->assertSame(0, $run->exitCode, $run->output);
        $this->assertSame([['authorizes', 'App\Policies\CheckoutablePolicy::checkout', 8]], $this->steps($run));
    }

    public function test_a_guessed_ability_is_not_followed_and_the_walk_is_incomplete(): void
    {
        $run = $this->exocomp(['reaches', 'App\Http\Controllers\AssetController::edit', 'App\Policies\AssetPolicy::update', '--json']);

        $this->assertSame(3, $run->exitCode, $run->output);
        $this->assertSame(['found' => false, 'complete' => false], array_intersect_key((array) json_decode($run->lines()[0], true), ['found' => 0, 'complete' => 0]));

        $stops = array_values(array_filter($this->records($run), static fn (array $record): bool => ($record['kind'] ?? null) === 'unresolved'));

        $this->assertSame(
            [['app/Http/Controllers/AssetController.php', 18, 'an authorization check that names no ability, so Laravel guesses it from the calling method\'s name; which policy method runs is not followed']],
            array_map(static fn (array $record): array => [$record['file'], $record['line'], $record['note']], $stops),
        );
    }

    /**
     * @param  list<string>  $arguments
     */
    private function exocomp(array $arguments): Run
    {
        return Cli::run([...$arguments, '--project', (string) $this->project?->root]);
    }

    /**
     * @return list<array{mixed, mixed, mixed}>
     */
    private function steps(Run $run): array
    {
        return array_map(static fn (array $record): array => [$record['kind'], $record['fqn'], $record['line']], $this->records($run));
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
