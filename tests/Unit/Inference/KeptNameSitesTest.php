<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Tests\Unit\Inference;

use PHPUnit\Framework\TestCase;
use Vusys\Exocomp\Tests\Support\Cli;
use Vusys\Exocomp\Tests\Support\Run;
use Vusys\Exocomp\Tests\Support\TemporaryProject;

/**
 * `references-to` on a class answers from the names the index kept for each file, rather than
 * parsing every file that mentions it (#141). What is kept is a fact about the file's bytes
 * alone; anything decided by another file is decided when the question is asked, so a change
 * elsewhere still changes the answer, and a file whose bytes are not the ones indexed is read.
 */
final class KeptNameSitesTest extends TestCase
{
    private const string PSR4 = <<<'PHP'
        <?php
        $vendorDir = dirname(__DIR__);
        $baseDir = dirname($vendorDir);
        return array('App\\' => array($baseDir . '/app'));
        PHP;

    private const string SEND_REPLY = <<<'PHP'
        <?php
        namespace App\Jobs;
        use App\Misc\Mail;
        class SendReply
        {
            public function handle(Mail $mail): void
            {
                \MailHelper::setMailDriver($mail);
            }
        }
        PHP;

    private ?TemporaryProject $project = null;

    protected function tearDown(): void
    {
        $this->project?->destroy();
    }

    /**
     * The alias lives in `config/app.php`, and `SendReply.php` is not touched: only its kept
     * names are, and an alias registered after they were kept must still be matched.
     */
    public function test_an_alias_registered_after_indexing_changes_the_answer_of_an_unchanged_file(): void
    {
        $project = $this->project(['app/Jobs/SendReply.php' => self::SEND_REPLY]);
        $this->exocomp(['index', '--warm']);

        $this->assertSame(
            [['App\Jobs', 3, 'import', 'resolved'], ['App\Jobs\SendReply::handle', 6, 'name', 'resolved']],
            $this->sites($this->exocomp(['references-to', 'App\Misc\Mail', '--json'])),
        );

        $project->write('config/app.php', "<?php\nreturn ['aliases' => ['MailHelper' => App\\Misc\\Mail::class]];\n");

        $this->assertSame(
            [['App\Jobs', 3, 'import', 'resolved'], ['App\Jobs\SendReply::handle', 6, 'name', 'resolved'], ['App\Jobs\SendReply::handle', 8, 'name', 'inferred']],
            $this->sites($this->exocomp(['references-to', 'App\Misc\Mail', '--json'])),
        );
    }

    /**
     * Under `--no-sync` the index is not brought up to date, but the file on disk is still what
     * is searched: its bytes no longer match what was kept, so it is parsed.
     */
    public function test_a_file_edited_after_indexing_is_answered_from_its_new_bytes(): void
    {
        $project = $this->project(['app/Jobs/SendReply.php' => self::SEND_REPLY]);
        $this->exocomp(['index', '--warm']);
        $project->write('app/Jobs/SendReply.php', str_replace('): void', '): Mail', self::SEND_REPLY));

        $this->assertSame(
            [['App\Jobs', 3, 'import', 'resolved'], ['App\Jobs\SendReply::handle', 6, 'name', 'resolved'], ['App\Jobs\SendReply::handle', 6, 'name', 'resolved']],
            $this->sites($this->exocomp(['references-to', 'App\Misc\Mail', '--json', '--no-sync'])),
        );
    }

    /**
     * Two files with the same bytes share what the index keeps, and a closure outside any class
     * is named by its file: each must come back under its own path.
     */
    public function test_files_with_the_same_bytes_are_each_answered_under_their_own_path(): void
    {
        $routes = "<?php\nuse App\\Misc\\Mail;\nreturn fn () => Mail::class;\n";
        $this->project(['routes/a.php' => $routes, 'routes/b.php' => $routes]);
        $this->exocomp(['index', '--warm']);

        $run = $this->exocomp(['references-to', 'App\Misc\Mail', '--json']);
        $contexts = array_column($this->records($run), 'context');

        $this->assertContains('{closure:routes/a.php:3}', $contexts, $run->output);
        $this->assertContains('{closure:routes/b.php:3}', $contexts, $run->output);
    }

    /**
     * `mail()` called in `namespace App\Misc` resolves to `App\Misc\mail`, which differs from the
     * class only in case, as Bagisto's `core()` does from `Webkul\Core\Core`. A function's name is
     * not the class's, and a rename must not rewrite it.
     */
    public function test_a_function_call_spelled_like_the_class_is_not_a_reference_to_it(): void
    {
        $this->project(['app/Misc/Mailer.php' => "<?php\nnamespace App\\Misc;\nclass Mailer\n{\n    public function send(): void { mail(); }\n}\n"]);
        $this->exocomp(['index', '--warm']);

        $run = $this->exocomp(['references-to', 'App\Misc\Mail', '--json']);

        $this->assertSame([], $this->sites($run));
        $this->assertSame(1, $run->exitCode, $run->output);
    }

    /**
     * @param  array<string, string>  $files
     */
    private function project(array $files): TemporaryProject
    {
        return $this->project = TemporaryProject::withFiles([
            'composer.json' => '{"name":"x/repro","autoload":{"psr-4":{"App\\\\":"app/"}},"autoload-dev":{"classmap":["routes/"]}}',
            'vendor/composer/autoload_psr4.php' => self::PSR4,
            'app/Misc/Mail.php' => "<?php\nnamespace App\\Misc;\nclass Mail\n{\n    public static function setMailDriver(\$mail): void {}\n}\n",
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
     * @return list<array<array-key, mixed>>
     */
    private function records(Run $run): array
    {
        return array_values(array_filter(
            array_map(static fn (string $line): mixed => json_decode($line, true), $run->lines()),
            static fn (mixed $record): bool => is_array($record) && isset($record['line']),
        ));
    }

    /**
     * @return list<array{mixed, mixed, mixed, mixed}>
     */
    private function sites(Run $run): array
    {
        return array_map(static fn (array $record): array => [$record['context'] ?? null, $record['line'] ?? null, $record['kind'] ?? null, $record['confidence'] ?? null], $this->records($run));
    }
}
