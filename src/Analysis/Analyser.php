<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Analysis;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;
use Vusys\Exocomp\Source\ParseFailure;
use Vusys\Exocomp\Source\SourceFile;

/**
 * Parses one file and extracts its declarations.
 *
 * The parser is created for the newest supported PHP version rather than a pinned one. That is
 * a correctness commitment, not a default: the reason for owning this engine at all is that
 * the obvious alternative could not see PHP 8.4 syntax, and a code-intelligence tool that
 * mis-parses a property hook is exactly the confidently-wrong failure the design rules out.
 *
 * Names are resolved with `replaceNodes: false` so nodes keep the spelling the file used —
 * `show` must be able to print the original bytes — while `extends`/`implements`/`use` still
 * resolve to fully-qualified names via the `resolvedName` attribute.
 */
final readonly class Analyser
{
    /**
     * Bytes beyond which a file is not parsed at all (#171). php-parser needs roughly a hundred
     * times a file's size in memory, more for a dense array literal, so Composer's 12.8 MB
     * optimised `autoload_static.php` died at PHP's 512 MB limit and took the whole run with
     * it. The largest hand-written source measured across real applications is under 1 MB and
     * the largest kept data class 2.3 MB; what lies beyond is generated maps and tables that
     * declare nothing anybody asks about.
     */
    public const int MAX_BYTES = 3_000_000;

    private Parser $parser;

    private NameResolver $nameResolver;

    public function __construct()
    {
        $this->parser = (new ParserFactory)->createForNewestSupportedVersion();
        $this->nameResolver = new NameResolver(null, ['replaceNodes' => false]);
    }

    /**
     * @param  bool  $nameSites  also keep every class name the file writes, as the index does
     *                           ({@see NameSiteCollector})
     */
    public function analyse(SourceFile $file, bool $nameSites = false): FileAnalysis
    {
        return $this->analyseWithAst($file, $nameSites)[0];
    }

    /**
     * The same analysis, keeping the resolved tree.
     *
     * Callers that go on to walk the AST themselves — reference finding, structural query —
     * would otherwise parse the file a second time, which on a corpus-wide sweep doubles the
     * only expensive part of the work.
     *
     * @return array{FileAnalysis, array<int, Node>}
     */
    public function analyseWithAst(SourceFile $file, bool $nameSites = false): array
    {
        if (strlen($file->contents) > self::MAX_BYTES) {
            throw new ParseFailure($file->displayPath, 1, sprintf(
                'not parsed: %.1f MB is over the %d MB limit for one file',
                strlen($file->contents) / 1_000_000,
                self::MAX_BYTES / 1_000_000,
            ));
        }

        try {
            $statements = $this->parser->parse($file->contents);
        } catch (Error $error) {
            throw new ParseFailure($file->displayPath, $error->getStartLine(), $error->getRawMessage());
        }

        if ($statements === null) {
            throw new ParseFailure($file->displayPath, 1, 'the parser produced no statements');
        }

        // Every visitor rides the one traversal. Names have to be resolved before anything can
        // be read off the tree, and both the anonymous-class and referenced-name collectors want
        // the same walk — a separate pass for each measured 14% slower over a large corpus.
        $anonymous = new AnonymousClassCollector($file);
        $references = new ReferenceCollector;
        $sites = $nameSites ? new NameSiteCollector($file) : null;
        $statements = new NodeTraverser($this->nameResolver, $anonymous, $references, ...($sites instanceof NameSiteCollector ? [$sites] : []))->traverse($statements);

        $collector = new DeclarationCollector($file);
        $collector->collect($statements);

        return [
            new FileAnalysis(
                $file,
                $collector->declarations(),
                $collector->imports(),
                $collector->namespaces(),
                $anonymous->found($collector),
                $references->names(),
                $sites?->sites(),
            ),
            $statements,
        ];
    }

    /**
     * Whether a call names a particular global function.
     *
     * An unqualified call inside a namespace resolves to the current namespace first and only
     * then falls back to global, so the name resolver reports `config()` written in
     * `App\Providers` as `App\Providers\config`. Comparing that against `config` finds
     * nothing — which is how a search for a helper call comes back empty in exactly the files
     * that are organised into namespaces, meaning all of them.
     */
    public static function isGlobalFunction(Node\Name $name, string $function): bool
    {
        if ($name->isUnqualified()) {
            return strcasecmp($name->toString(), $function) === 0;
        }

        return strcasecmp(ltrim(self::resolvedName($name), '\\'), $function) === 0;
    }

    /**
     * Resolves the fully-qualified name a `Name` node refers to, preferring what the name
     * resolver worked out over the literal spelling. A relative or imported short name means
     * nothing on its own — resolving it is precisely the thing grep cannot do.
     */
    /**
     * A name written inside a file, resolved the way PHP itself would resolve it: leading
     * backslash means absolute, `self`/`static` mean the enclosing class, an alias wins over
     * everything, and a bare name falls back to the current namespace.
     *
     * This is the half of name resolution a textual search cannot do, and it is needed wherever
     * a name is read out of something the parser did not resolve for us — a docblock, most of
     * all, since `@method Notifier fetch()` means whatever `Notifier` means in that file.
     *
     * @param  list<Import>  $imports
     */
    public static function qualify(string $name, ?string $classFqn, array $imports): string
    {
        if (str_starts_with($name, '\\')) {
            return ltrim($name, '\\');
        }

        if (in_array(strtolower($name), ['self', 'static', '$this'], true)) {
            return $classFqn ?? $name;
        }

        $head = explode('\\', $name)[0];

        foreach ($imports as $import) {
            if (strcasecmp($import->alias, $head) === 0) {
                $rest = array_slice(explode('\\', $name), 1);

                return $rest === [] ? $import->fqn : $import->fqn.'\\'.implode('\\', $rest);
            }
        }

        if ($classFqn !== null && ! str_contains($name, '\\')) {
            $segments = explode('\\', $classFqn);
            array_pop($segments);
            $namespace = implode('\\', $segments);

            if ($namespace !== '') {
                return $namespace.'\\'.$name;
            }
        }

        return $name;
    }

    /**
     * A call's arguments, or none for a first-class callable (`$x->m(...)`), which has no
     * arguments yet. php-parser asserts against asking it for them, so under `zend.assertions=1`
     * (the development default) calling `getArgs()` on one is a fatal error.
     *
     * @return list<Node\Arg>
     */
    public static function arguments(Node\Expr\CallLike $call): array
    {
        return $call->isFirstClassCallable() ? [] : array_values($call->getArgs());
    }

    /**
     * The node a call or member access is located at: its member's name. A chain is one
     * expression starting where its first call does, so placing each call at the expression's
     * start put every call in `Notice::make()->title()->send()` at `Notice`, lines away from
     * the name a reader is looking for (#130). Anything else is located where it starts.
     */
    public static function site(Node $node): Node
    {
        $name = match (true) {
            $node instanceof Node\Expr\MethodCall,
            $node instanceof Node\Expr\NullsafeMethodCall,
            $node instanceof Node\Expr\StaticCall,
            $node instanceof Node\Expr\PropertyFetch,
            $node instanceof Node\Expr\NullsafePropertyFetch,
            $node instanceof Node\Expr\StaticPropertyFetch,
            $node instanceof Node\Expr\ClassConstFetch => $node->name,
            default => null,
        };

        return $name instanceof Node && $name->getStartFilePos() >= 0 ? $name : $node;
    }

    public static function resolvedName(Node\Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');

        if ($resolved instanceof Node\Name) {
            return $resolved->toString();
        }

        $namespaced = $name->getAttribute('namespacedName');

        if ($namespaced instanceof Node\Name) {
            return $namespaced->toString();
        }

        return $name->toString();
    }
}
