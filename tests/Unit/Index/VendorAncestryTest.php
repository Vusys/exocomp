<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Index;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * A project class's ancestry is followed through the classes Composer places in `vendor/`, with
 * only the source roots indexed (#129, #128): `User extends Authenticatable extends Model` is a
 * subclass of `Model`. Where a chain cannot be followed, the answer says so.
 */
final class VendorAncestryTest extends TestCase
{
    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->destroy();
    }

    public function test_subclasses_implementors_and_trait_users_follow_vendor_parents(): void
    {
        $subclasses = $this->exocomp(['subclasses', 'Acme\Orm\Model', '--json']);

        $this->assertSame(0, $subclasses->exitCode, $subclasses->errors);
        $this->assertSame(['App\Models\Post', 'App\Models\User'], $this->fqns($subclasses));

        $implementors = $this->exocomp(['implementors', 'Acme\Orm\Contracts\Persistable', '--json']);

        $this->assertSame(0, $implementors->exitCode, $implementors->errors);
        $this->assertSame(['App\Models\Post', 'App\Models\User'], $this->fqns($implementors));

        $users = $this->exocomp(['traits-users', 'Acme\Orm\Concerns\Notifiable', '--json']);

        $this->assertSame(0, $users->exitCode, $users->errors);
        $this->assertSame(['App\Models\User'], $this->fqns($users));

        // `--direct` is still the classes that write the edge.
        $direct = $this->exocomp(['subclasses', 'Acme\Orm\Model', '--direct', '--json']);

        $this->assertSame(['App\Models\Post'], $this->fqns($direct));
    }

    public function test_a_receiver_predicate_follows_vendor_parents(): void
    {
        $this->project()->write('app/Http/Profile.php', "<?php\nnamespace App\\Http;\nuse App\\Models\\User;\nclass Profile\n{\n    public function save(User \$user) { \$user->touch(); }\n}\n");

        $run = $this->exocomp(['query', '$X->touch()', '--receiver-extends', 'Acme\Orm\Model', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame([['app/Http/Profile.php', 6]], array_map(static fn (array $record): array => [$record['file'], $record['line']], $this->records($run, 'file')));
    }

    public function test_a_vendor_file_that_changes_is_read_again(): void
    {
        $this->exocomp(['subclasses', 'Acme\Orm\Model']);
        $this->project()->write('vendor/acme/orm/src/Auth/User.php', "<?php\nnamespace Acme\\Orm\\Auth;\nclass User {}\n");

        $run = $this->exocomp(['subclasses', 'Acme\Orm\Model', '--json']);

        $this->assertSame(['App\Models\Post'], $this->fqns($run));
    }

    public function test_a_chain_that_cannot_be_followed_is_listed_as_undecided(): void
    {
        $this->project()->write('app/Models/Orphan.php', "<?php\nnamespace App\\Models;\nclass Orphan extends \\Missing\\Base {}\n");

        $run = $this->exocomp(['subclasses', 'Acme\Orm\Model', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame(['App\Models\Post', 'App\Models\User'], $this->fqns($run));
        $this->assertSame(['App\Models\Orphan'], $this->fqns($run, unresolved: true));

        // With nothing found, the answer is incomplete rather than "none".
        $this->project()->delete('app/Models/User.php');
        $none = $this->exocomp(['subclasses', 'Acme\Orm\Auth\User', '--json']);

        $this->assertSame(3, $none->exitCode, $none->errors);
        $this->assertSame([], $this->fqns($none));
        $this->assertSame(['App\Models\Orphan'], $this->fqns($none, unresolved: true));
    }

    public function test_a_laravel_class_alias_is_followed_as_a_parent(): void
    {
        $this->project()->write('config/app.php', "<?php\nreturn ['aliases' => ['Eloquent' => Acme\\Orm\\Model::class]];\n");
        $this->project()->write('app/Models/Legacy.php', "<?php\nnamespace App\\Models;\nclass Legacy extends \\Eloquent {}\n");

        $run = $this->exocomp(['subclasses', 'Acme\Orm\Model', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame(['App\Models\Legacy', 'App\Models\Post', 'App\Models\User'], $this->fqns($run));
        $this->assertSame([], $this->fqns($run, unresolved: true));
    }

    public function test_a_built_in_parent_is_followed(): void
    {
        $this->project()->write('app/Failure.php', "<?php\nnamespace App;\nclass Failure extends \\RuntimeException {}\n");

        $run = $this->exocomp(['implementors', 'Throwable', '--json']);

        $this->assertSame(0, $run->exitCode, $run->errors);
        $this->assertSame(['App\Failure'], $this->fqns($run));
    }

    public function test_providers_extending_a_vendor_provider_are_read(): void
    {
        $this->project()->write('vendor/laravel/framework/src/Illuminate/Support/ServiceProvider.php', "<?php\nnamespace Illuminate\\Support;\nabstract class ServiceProvider { protected \$app; }\n");
        $this->project()->write('vendor/acme/panels/src/PanelProvider.php', "<?php\nnamespace Acme\\Panels;\nuse Illuminate\\Support\\ServiceProvider;\nabstract class PanelProvider extends ServiceProvider {}\n");
        $this->project()->write('app/Providers/AppServiceProvider.php', "<?php\nnamespace App\\Providers;\nuse Illuminate\\Support\\ServiceProvider;\nclass AppServiceProvider extends ServiceProvider { public function register() {} }\n");
        $this->project()->write('app/Providers/PaymentProvider.php', <<<'PHP'
            <?php
            namespace App\Providers;
            use Acme\Panels\PanelProvider;
            class PaymentProvider extends PanelProvider
            {
                public function register()
                {
                    $this->app->bind(\App\Contracts\Gateway::class, \App\Services\StripeGateway::class);
                }
            }
            PHP);
        $this->project()->write('app/Providers/MorphProvider.php', <<<'PHP'
            <?php
            namespace App\Providers;
            use Acme\Panels\PanelProvider;
            use Illuminate\Database\Eloquent\Relations\Relation;
            class MorphProvider extends PanelProvider
            {
                public function boot()
                {
                    Relation::enforceMorphMap(['post' => \App\Models\Post::class]);
                }
            }
            PHP);

        $bindings = $this->exocomp(['bindings', '--json']);

        $this->assertSame(0, $bindings->exitCode, $bindings->errors);
        $this->assertSame(
            [['App\Contracts\Gateway', 'App\Services\StripeGateway', 'app/Providers/PaymentProvider.php']],
            array_map(static fn (array $record): array => [$record['abstract'], $record['concrete'], $record['file']], $this->records($bindings, 'abstract')),
        );

        $morphs = $this->exocomp(['morph-map', '--json']);

        $this->assertSame(0, $morphs->exitCode, $morphs->errors);
        $this->assertSame(
            [['post', 'App\Models\Post']],
            array_map(static fn (array $record): array => [$record['alias'], $record['class']], $this->records($morphs, 'alias')),
        );
    }

    public function test_a_provider_whose_ancestry_cannot_be_followed_makes_none_incomplete(): void
    {
        $this->project()->write('vendor/laravel/framework/src/Illuminate/Support/ServiceProvider.php', "<?php\nnamespace Illuminate\\Support;\nabstract class ServiceProvider { protected \$app; }\n");
        $this->project()->write('app/Providers/AppServiceProvider.php', "<?php\nnamespace App\\Providers;\nuse Illuminate\\Support\\ServiceProvider;\nclass AppServiceProvider extends ServiceProvider { public function register() {} }\n");
        $this->project()->write('app/Providers/HorizonServiceProvider.php', "<?php\nnamespace App\\Providers;\nuse Missing\\Horizon\\HorizonApplicationServiceProvider;\nclass HorizonServiceProvider extends HorizonApplicationServiceProvider\n{\n    public function register() { \$this->app->singleton(\\App\\Jobs\\Repository::class, \\App\\Jobs\\CustomRepository::class); }\n}\n");

        $run = $this->exocomp(['bindings', '--json']);

        $this->assertSame(3, $run->exitCode, $run->errors);
        $this->assertContains('1 possible service provider not read, because its ancestry runs into a class that is not indexed, built in, an alias, or anywhere Composer would place it, so whether it is a service provider is not known: App\Providers\HorizonServiceProvider (Missing\Horizon\HorizonApplicationServiceProvider cannot be read)', array_column($this->records($run, 'note'), 'note'));
    }

    private function project(): TemporaryProject
    {
        return $this->project ??= TemporaryProject::withFiles([
            'composer.json' => '{"name":"x/rp2","require":{"laravel/framework":"^12.0"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
            'vendor/composer/autoload_psr4.php' => <<<'PHP'
                <?php
                $vendorDir = dirname(__DIR__);
                $baseDir = dirname($vendorDir);
                return array(
                    'App\\' => array($baseDir . '/app'),
                    'Acme\\Orm\\' => array($vendorDir . '/acme/orm/src'),
                    'Acme\\Panels\\' => array($vendorDir . '/acme/panels/src'),
                    'Illuminate\\' => array($vendorDir . '/laravel/framework/src/Illuminate'),
                );
                PHP,
            'vendor/acme/orm/src/Contracts/Persistable.php' => "<?php\nnamespace Acme\\Orm\\Contracts;\ninterface Persistable {}\n",
            'vendor/acme/orm/src/Concerns/Notifiable.php' => "<?php\nnamespace Acme\\Orm\\Concerns;\ntrait Notifiable {}\n",
            'vendor/acme/orm/src/Model.php' => "<?php\nnamespace Acme\\Orm;\nabstract class Model implements Contracts\\Persistable {}\n",
            'vendor/acme/orm/src/Auth/User.php' => "<?php\nnamespace Acme\\Orm\\Auth;\nuse Acme\\Orm\\Model;\nuse Acme\\Orm\\Concerns\\Notifiable;\nclass User extends Model { use Notifiable; }\n",
            'app/Models/Post.php' => "<?php\nnamespace App\\Models;\nuse Acme\\Orm\\Model;\nclass Post extends Model {}\n",
            'app/Models/User.php' => "<?php\nnamespace App\\Models;\nuse Acme\\Orm\\Auth\\User as Authenticatable;\nclass User extends Authenticatable {}\n",
        ]);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function exocomp(array $arguments): Run
    {
        return Cli::inProject($this->project(), $arguments);
    }

    /**
     * @return list<string>
     */
    private function fqns(Run $run, bool $unresolved = false): array
    {
        $fqns = array_map(
            static fn (array $record): string => (string) $record['fqn'],
            array_filter($this->records($run, 'fqn'), static fn (array $record): bool => ($record['unresolved'] ?? false) === $unresolved),
        );
        sort($fqns);

        return $fqns;
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function records(Run $run, string $with): array
    {
        return array_values(array_filter(
            array_map(static fn (string $line): mixed => json_decode($line, true), $run->lines()),
            static fn (mixed $record): bool => is_array($record) && isset($record[$with]),
        ));
    }
}
