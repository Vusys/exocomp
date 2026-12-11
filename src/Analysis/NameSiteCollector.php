<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Analysis;

use PhpParser\Node;
use PhpParser\Node\UseItem;
use PhpParser\NodeVisitorAbstract;
use Vusys\Exocomp\Inference\ReferenceScanner;
use Vusys\Exocomp\Source\SourceFile;
use Vusys\Exocomp\Symbol\Identifier;

/**
 * Every place a file writes a class name, resolved, with what a reference to it reports.
 *
 * This is what lets `references-to` answer for a class without parsing the files that mention
 * it (#141). A class reference is decided by the name alone, so once the names are resolved and
 * kept, matching them against a class is a lookup: a question about a model every file names cost
 * more than indexing the project, because each of those files was parsed again to answer it.
 *
 * The sites belong to the file's bytes, like everything else the index keeps, so where a context
 * would name the file's path (a closure or an anonymous class outside any class) it holds
 * {@see self::PATH} instead, and the reader puts the path back.
 *
 * Function and constant names are not kept: `count()` and `true` are never a class, and they are
 * most of the names in a file.
 */
final class NameSiteCollector extends NodeVisitorAbstract
{
    /** Stands for the file's path in a context; no name or path holds a NUL byte. */
    public const string PATH = "\0";

    public const string IMPORT = 'import';

    public const string NAME = 'name';

    /** @var array<string, list<array{string, string, int, int, string, string}>> */
    private array $sites = [];

    private string $namespace = '';

    private ?Node\Name $namespaceName = null;

    private ?UseItem $use = null;

    /** @var array<int, true> */
    private array $notClasses = [];

    /** @var list<string> */
    private array $classes = [];

    /** @var list<string> */
    private array $functions = [];

    public function __construct(private readonly SourceFile $file) {}

    public function enterNode(Node $node): null
    {
        if ($node instanceof Node\Stmt\Namespace_) {
            $this->namespace = $node->name?->toString() ?? '';
            // `namespace App\Server\Proxy;` declares a namespace; it does not mention the class
            // `App\Server\Proxy` beside it.
            $this->namespaceName = $node->name;
        }

        if ($node instanceof Node\Stmt\ClassLike) {
            $this->classes[] = $node->namespacedName?->toString() ?? $node->name?->toString() ?? AnonymousClass::nameAt(self::PATH, $node->getStartLine());
        }

        if ($node instanceof Node\FunctionLike) {
            $this->functions[] = $this->functionName($node);
        }

        // The name inside a `use` statement is the same reference as the statement itself.
        if ($node instanceof UseItem) {
            $this->use = $node;
            $this->add(self::IMPORT, $node->name->toString(), $node);

            return null;
        }

        if ($this->use instanceof UseItem) {
            return null;
        }

        if (($node instanceof Node\Expr\FuncCall || $node instanceof Node\Expr\ConstFetch) && $node->name instanceof Node\Name) {
            $this->notClasses[spl_object_id($node->name)] = true;
        }

        if ($node instanceof Node\Name && $node !== $this->namespaceName && ! isset($this->notClasses[spl_object_id($node)])) {
            $this->add(self::NAME, Analyser::resolvedName($node), $node);
        }

        return null;
    }

    public function leaveNode(Node $node): null
    {
        if ($node === $this->use) {
            $this->use = null;
        }

        if ($node instanceof Node\Stmt\ClassLike) {
            array_pop($this->classes);
        }

        if ($node instanceof Node\FunctionLike) {
            array_pop($this->functions);
        }

        return null;
    }

    /**
     * Keyed by the folded name, each `[kind, name, line, column, snippet, context]`.
     *
     * @return array<string, list<array{string, string, int, int, string, string}>>
     */
    public function sites(): array
    {
        return $this->sites;
    }

    private function add(string $kind, string $name, Node $node): void
    {
        $start = $node->getStartFilePos();
        $end = $node->getEndFilePos();
        $source = $start < 0 || $end < $start ? '' : $this->file->slice($start, $end);
        $flat = trim((string) preg_replace('/\s+/', ' ', $source));

        $this->sites[Identifier::fold($name)][] = [
            $kind,
            $name,
            $node->getStartLine(),
            $start < 0 ? 1 : $this->file->columnAt($start),
            strlen($flat) <= 90 ? $flat : mb_strcut($flat, 0, 90, 'UTF-8').'…',
            $this->context(),
        ];
    }

    private function context(): string
    {
        $class = $this->classes === [] ? null : $this->classes[count($this->classes) - 1];
        $function = $this->functions === [] ? null : $this->functions[count($this->functions) - 1];

        if ($class !== null && $function !== null) {
            return $class.'::'.$function;
        }

        return $class ?? $function ?? ($this->namespace === '' ? '(global)' : $this->namespace);
    }

    private function functionName(Node\FunctionLike $node): string
    {
        return match (true) {
            $node instanceof Node\Stmt\ClassMethod => $node->name->toString(),
            $node instanceof Node\Stmt\Function_ => $node->name->toString(),
            default => ReferenceScanner::closureName(
                $this->functions === [] ? null : $this->functions[count($this->functions) - 1],
                $this->classes === [] ? self::PATH : null,
                $node->getStartLine(),
            ),
        };
    }
}
