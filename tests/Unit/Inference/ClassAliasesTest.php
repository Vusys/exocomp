<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Inference;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * A class alias Laravel's `AliasLoader` registers, from `config/app.php` or from a package's
 * `extra.laravel.aliases`, is the class it names (#165). `\MailHelper::setMailDriver()` is a
 * call to `App\Misc\Mail::setMailDriver()`, and a call on a global class that nothing declares
 * or registers is not a resolved call on it.
 */
final class ClassAliasesTest extends TestCase
{
    private const string PSR4 = <<<'PHP'
        <?php
        $vendorDir = dirname(__DIR__);
        $baseDir = dirname($vendorDir);
        return array(
            'App\\' => array($baseDir . '/app'),
            'Illuminate\\' => array($vendorDir . '/laravel/framework/src/Illuminate'),
            'TorMorten\\Eventy\\' => array($vendorDir . '/tormjens/eventy/src'),
        );
        PHP;

    private const string FRAMEWORK = 'vendor/laravel/framework/src/Illuminate/';

    private const string SEND_REPLY = <<<'PHP'
        <?php
        namespace App\Jobs;
        class SendReply
        {
            public function handle($mailbox): void
            {
                \MailHelper::setMailDriver($mailbox);
                \Mail::raw('hello');
            }
        }
        PHP;

    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->destroy();
    }

    public function test_an_alias_in_config_app_is_the_class_it_names(): void
    {
        $this->project([
            'config/app.php' => <<<'PHP'
                <?php
                return [
                    'aliases' => [
                        'Mail' => Illuminate\Support\Facades\Mail::class,
                        'MailHelper' => App\Misc\Mail::class,
                    ],
                ];
                PHP,
            'app/Jobs/SendReply.php' => self::SEND_REPLY,
        ]);

        $callers = $this->exocomp(['callers-of', 'App\Misc\Mail::setMailDriver', '--json']);

        $this->assertSame(0, $callers->exitCode, $callers->errors);
        $this->assertSame([['App\Jobs\SendReply::handle', 7, 'resolved']], $this->sites($callers));

        $references = $this->exocomp(['references-to', 'App\Misc\Mail', '--json']);

        $this->assertSame(0, $references->exitCode, $references->errors);
        // The name written is the alias's, which renaming the class does not rewrite.
        $this->assertSame([['App\Jobs\SendReply::handle', 7, 'inferred']], $this->sites($references, 'context'));

        $facade = $this->exocomp(['references-to', 'Illuminate\Support\Facades\Mail', '--json']);

        $this->assertSame(0, $facade->exitCode, $facade->errors);
        $this->assertSame([['App\Jobs\SendReply::handle', 8, 'inferred']], $this->sites($facade, 'context'));

        $calls = $this->records($this->exocomp(['calls-from', 'App\Jobs\SendReply::handle', '--json']));

        $this->assertSame(
            [['App\Misc\Mail::setMailDriver', 'resolved', 'MailHelper is an alias of App\Misc\Mail in config/app.php:5'], ['Illuminate\Support\Facades\Mail::raw', 'resolved']],
            [[$calls[0]['fqn'], $calls[0]['confidence'], $calls[0]['reason']], [$calls[1]['fqn'], $calls[1]['confidence']]],
        );
    }

    public function test_an_alias_a_package_discovers_is_inferred(): void
    {
        $this->project([
            'vendor/composer/installed.json' => (string) json_encode(['packages' => [[
                'name' => 'tormjens/eventy',
                'extra' => ['laravel' => ['aliases' => ['Eventy' => 'TorMorten\Eventy\Facades\Events']]],
            ]]]),
            'vendor/tormjens/eventy/src/Facades/Events.php' => <<<'PHP'
                <?php
                namespace TorMorten\Eventy\Facades;
                use Illuminate\Support\Facades\Facade;
                class Events extends Facade
                {
                    protected static function getFacadeAccessor() { return 'eventy'; }
                }
                PHP,
            'app/Jobs/Filter.php' => <<<'PHP'
                <?php
                namespace App\Jobs;
                class Filter
                {
                    public function handle(): void
                    {
                        \Eventy::filter('x', 1);
                    }
                }
                PHP,
        ]);

        $references = $this->exocomp(['references-to', 'TorMorten\Eventy\Facades\Events', '--json']);

        $this->assertSame(0, $references->exitCode, $references->errors);
        $this->assertSame([['App\Jobs\Filter::handle', 7, 'inferred']], $this->sites($references, 'context'));

        $facade = $this->exocomp(['facade', 'Eventy', '--json']);

        $this->assertSame('TorMorten\Eventy\Facades\Events', $this->records($facade)[0]['facade'] ?? null, $facade->output);
    }

    public function test_a_package_the_application_will_not_discover_registers_no_alias(): void
    {
        $this->project([
            'composer.json' => '{"name":"x/repro","require":{"laravel/framework":"5.5.*"},"autoload":{"psr-4":{"App\\\\":"app/"}},"extra":{"laravel":{"dont-discover":["tormjens/eventy"]}}}',
            'vendor/composer/installed.json' => (string) json_encode([[
                'name' => 'tormjens/eventy',
                'extra' => ['laravel' => ['aliases' => ['Eventy' => 'TorMorten\Eventy\Facades\Events']]],
            ]]),
            'app/Jobs/Filter.php' => <<<'PHP'
                <?php
                namespace App\Jobs;
                class Filter
                {
                    public function handle(): void
                    {
                        \Eventy::filter('x', 1);
                    }
                }
                PHP,
        ]);

        $calls = $this->records($this->exocomp(['calls-from', 'App\Jobs\Filter::handle', '--json']));

        $this->assertSame([[null, 'textual']], array_map(static fn (array $call): array => [$call['fqn'], $call['confidence']], $calls));
    }

    public function test_a_call_on_a_global_class_nothing_declares_or_registers_is_unresolved(): void
    {
        $this->project([
            'config/app.php' => "<?php\nreturn ['aliases' => ['Mail' => Illuminate\\Support\\Facades\\Mail::class]];\n",
            'app/Jobs/SendReply.php' => self::SEND_REPLY,
        ]);

        $calls = array_column($this->records($this->exocomp(['calls-from', 'App\Jobs\SendReply::handle', '--json'])), null, 'line');

        $this->assertSame([null, 'textual'], [$calls[7]['fqn'], $calls[7]['confidence']]);
        $this->assertSame('MailHelper: no such class is indexed or autoloadable, and no alias registers it', $calls[7]['reason']);

        $callers = $this->exocomp(['callers-of', 'App\Misc\Mail::setMailDriver', '--json', '--all-unresolved']);

        // Not a clean miss: the call could be one, and says why it was not decided.
        $this->assertSame(3, $callers->exitCode, $callers->output);
    }

    public function test_the_aliases_laravel_11_merges_into_its_defaults_are_read(): void
    {
        $this->project([
            'config/app.php' => <<<'PHP'
                <?php
                use Illuminate\Support\Facades\Facade;
                return [
                    'aliases' => Facade::defaultAliases()->merge([
                        'MailHelper' => App\Misc\Mail::class,
                    ])->toArray(),
                ];
                PHP,
            self::FRAMEWORK.'Support/Facades/Facade.php' => <<<'PHP'
                <?php
                namespace Illuminate\Support\Facades;
                use Illuminate\Support\Collection;
                abstract class Facade
                {
                    public static function defaultAliases()
                    {
                        return new Collection([
                            'Mail' => Mail::class,
                        ]);
                    }
                }
                PHP,
            'app/Jobs/SendReply.php' => self::SEND_REPLY,
        ]);

        $calls = $this->records($this->exocomp(['calls-from', 'App\Jobs\SendReply::handle', '--json']));

        $this->assertSame(
            [['App\Misc\Mail::setMailDriver', 'resolved'], ['Illuminate\Support\Facades\Mail::raw', 'resolved']],
            array_map(static fn (array $call): array => [$call['fqn'], $call['confidence']], $calls),
        );
    }

    public function test_aliases_that_are_not_written_as_a_literal_are_reported_not_guessed(): void
    {
        $this->project([
            'config/app.php' => "<?php\nreturn ['aliases' => require __DIR__.'/aliases.php'];\n",
            'app/Jobs/SendReply.php' => self::SEND_REPLY,
        ]);

        $calls = array_column($this->records($this->exocomp(['calls-from', 'App\Jobs\SendReply::handle', '--json'])), null, 'line');

        $this->assertSame([null, 'textual'], [$calls[7]['fqn'], $calls[7]['confidence']]);
        $this->assertSame('MailHelper: no such class is indexed or autoloadable; config/app.php builds its aliases in a way this tool cannot read, so it may be one of them', $calls[7]['reason']);
    }

    /**
     * @param  array<string, string>  $files
     */
    private function project(array $files): void
    {
        $this->project = TemporaryProject::withFiles([
            'artisan' => '',
            'composer.json' => '{"name":"x/repro","require":{"laravel/framework":"5.5.*"},"autoload":{"psr-4":{"App\\\\":"app/"}}}',
            'vendor/composer/autoload_psr4.php' => self::PSR4,
            self::FRAMEWORK.'Support/Facades/Facade.php' => "<?php\nnamespace Illuminate\\Support\\Facades;\nabstract class Facade {}\n",
            self::FRAMEWORK.'Support/Facades/Mail.php' => <<<'PHP'
                <?php
                namespace Illuminate\Support\Facades;
                class Mail extends Facade
                {
                    protected static function getFacadeAccessor() { return 'mailer'; }
                }
                PHP,
            'app/Misc/Mail.php' => <<<'PHP'
                <?php
                namespace App\Misc;
                class Mail
                {
                    public static function setMailDriver($mailbox): void {}
                }
                PHP,
            ...$files,
        ]);
    }

    /**
     * @param  list<string>  $arguments
     */
    private function exocomp(array $arguments): Run
    {
        return Cli::run([...$arguments, '--project', (string) $this->project?->root]);
    }

    /**
     * Each record's declaration, line and confidence.
     *
     * @return list<array{mixed, mixed, mixed}>
     */
    private function sites(Run $run, string $declaration = 'fqn'): array
    {
        return array_map(static fn (array $record): array => [$record[$declaration], $record['line'], $record['confidence']], $this->records($run));
    }

    /**
     * @return list<array<array-key, mixed>>
     */
    private function records(Run $run): array
    {
        return array_values(array_filter(
            array_map(static fn (string $line): mixed => json_decode($line, true), $run->lines()),
            static fn (mixed $record): bool => is_array($record) && isset($record['line']),
        ));
    }
}
