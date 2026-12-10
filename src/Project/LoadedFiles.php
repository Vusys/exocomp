<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Project;

use PhpParser\Error;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\MagicConst\Dir;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;

/**
 * The files Composer's `autoload.files` loads, and the files those load in turn (#138).
 *
 * A helper file is often a loader rather than a declaration: Coolify's `includeHelpers.php`
 * requires every file in `bootstrap/helpers/` through a `glob()`, and those hold the 559
 * functions the application runs on. Three shapes are followed, because their target can be
 * read off the page: a `require`/`include` (or `_once`) of a literal path or of
 * `__DIR__.'/literal'`, and a `foreach (glob(<one of those>) as $f)` whose body requires `$f`,
 * the `glob()` written in the loop or assigned to the variable it walks.
 * Anything else is not guessed at; it is returned as unfollowed, so an answer can say that it
 * may be missing what that line loads.
 */
final class LoadedFiles
{
    /**
     * @param  list<string>  $files  absolute paths
     * @return array{list<string>, list<array{string, int}>} the files that exist, the given ones
     *                                                       first; and each include not followed,
     *                                                       as file and line
     */
    public static function follow(array $files): array
    {
        $parser = new ParserFactory()->createForNewestSupportedVersion();
        $finder = new NodeFinder;
        $queue = $files;
        $found = [];
        $unfollowed = [];

        while ($queue !== []) {
            $file = self::normalise(array_shift($queue));

            // Dependencies are vendor's to declare; following `vendor/autoload.php` would only
            // walk Composer's own loader.
            if (isset($found[$file]) || ! is_file($file) || str_contains($file, '/vendor/')) {
                continue;
            }

            $found[$file] = true;
            $contents = (string) @file_get_contents($file);

            if (preg_match('/\b(?:require|include)(?:_once)?\b/i', $contents) !== 1) {
                continue;
            }

            try {
                $statements = $parser->parse($contents) ?? [];
            } catch (Error) {
                continue;
            }

            $directory = dirname($file);
            $handled = [];
            $globs = [];

            // `$files = glob(…); foreach ($files as $file)`, as Coolify writes it.
            foreach ($finder->findInstanceOf($statements, Expr\Assign::class) as $assign) {
                if ($assign->var instanceof Expr\Variable && is_string($assign->var->name)) {
                    $globs[$assign->var->name] = self::globbed($assign->expr, $directory);
                }
            }

            foreach ($finder->findInstanceOf($statements, Foreach_::class) as $loop) {
                $pattern = $loop->expr instanceof Expr\Variable && is_string($loop->expr->name)
                    ? $globs[$loop->expr->name] ?? null
                    : self::globbed($loop->expr, $directory);

                if ($pattern === null || ! $loop->valueVar instanceof Expr\Variable) {
                    continue;
                }

                foreach ($finder->findInstanceOf($loop->stmts, Expr\Include_::class) as $include) {
                    if ($include->expr instanceof Expr\Variable && $include->expr->name === $loop->valueVar->name) {
                        $handled[spl_object_id($include)] = true;
                        $queue = [...$queue, ...(glob($pattern) ?: [])];
                    }
                }
            }

            foreach ($finder->findInstanceOf($statements, Expr\Include_::class) as $include) {
                if (isset($handled[spl_object_id($include)])) {
                    continue;
                }

                $path = self::path($include->expr, $directory);

                if ($path === null) {
                    $unfollowed[] = [$file, $include->getStartLine()];
                } else {
                    $queue[] = $path;
                }
            }
        }

        return [array_keys($found), $unfollowed];
    }

    private static function globbed(Expr $call, string $directory): ?string
    {
        if (! $call instanceof Expr\FuncCall || ! $call->name instanceof Name || strcasecmp($call->name->toString(), 'glob') !== 0) {
            return null;
        }

        $argument = $call->args[0] ?? null;

        return $argument instanceof Arg ? self::path($argument->value, $directory) : null;
    }

    /**
     * A literal path, relative to the including file as PHP falls back to, or `__DIR__.'/…'`.
     */
    private static function path(Expr $expression, string $directory): ?string
    {
        if ($expression instanceof String_) {
            return str_starts_with($expression->value, '/') ? $expression->value : $directory.'/'.$expression->value;
        }

        if ($expression instanceof Expr\BinaryOp\Concat && $expression->left instanceof Dir && $expression->right instanceof String_) {
            return $directory.$expression->right->value;
        }

        return null;
    }

    /**
     * `.` and `..` folded out without resolving links, so the path stays under the project
     * root as the caller spelled it and can be shown relative to it.
     */
    private static function normalise(string $path): string
    {
        $parts = [];

        foreach (explode('/', $path) as $part) {
            if ($part === '.' || ($part === '' && $parts !== [])) {
                continue;
            }

            if ($part === '..' && $parts !== [] && end($parts) !== '') {
                array_pop($parts);

                continue;
            }

            $parts[] = $part;
        }

        return implode('/', $parts);
    }
}
