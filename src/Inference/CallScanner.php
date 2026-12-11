<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Inference;

use PhpParser\Node;
use PhpParser\NodeVisitorAbstract;
use Vusys\Exocomp\Analysis\Analyser;
use Vusys\Exocomp\Analysis\FileAnalysis;
use Vusys\Exocomp\Analysis\LiteralValue;
use Vusys\Exocomp\Index\SymbolGraph;
use Vusys\Exocomp\Index\SymbolRecord;
use Vusys\Exocomp\Symbol\Confidence;
use Vusys\Exocomp\Symbol\Identifier;

/**
 * The calls one declaration makes.
 *
 * This is the inverse of reference finding and it fails in the same places, for the same
 * reasons — a receiver whose type is not written down cannot be followed. The framework edges
 * that would close most of the remaining gaps in a Laravel application (a dispatched job, an
 * event, a container binding, a facade) are a later phase; until then a call through any of
 * them is reported as unresolved rather than quietly omitted, so a caller can see the graph is
 * disconnected at those joints instead of believing it is complete.
 */
final class CallScanner extends NodeVisitorAbstract
{
    private const string GATE = 'Illuminate\Support\Facades\Gate';

    /**
     * Where each spelling of an authorization check takes its ability: `authorizeForUser()` is
     * given the user first.
     *
     * @var array<string, int>
     */
    private const array GATE_METHODS = ['authorize' => 0, 'authorizeforuser' => 1, 'can' => 0, 'cannot' => 0, 'cant' => 0];

    /** @var array<string, int> */
    private const array GATE_FACADE = ['allows' => 0, 'denies' => 0, 'check' => 0, 'any' => 0, 'none' => 0, 'authorize' => 0, 'inspect' => 0];

    /** @var list<OutgoingCall> */
    private array $calls = [];

    /** @var list<Scope> the scopes a closure inside the body was entered from */
    private array $enclosing = [];

    /** The body itself, which is entered with the scope it was given rather than a new one. */
    private ?Node $root = null;

    public function __construct(
        private readonly FileAnalysis $analysis,
        private readonly TypeResolver $types,
        private Scope $scope,
        private readonly ?SymbolGraph $graph = null,
    ) {}

    /**
     * The function a call by this name runs. An unqualified call falls back to the global
     * namespace at runtime if the namespaced one does not exist, so resolving it to the
     * namespaced name unconditionally would report `App\str_repeat` for a call to `str_repeat`.
     * Shared by `calls-from`, `callers-of` and `references-to`, so they agree about a call.
     */
    public static function functionCalled(Node\Name $name, ?SymbolGraph $graph): string
    {
        $resolved = Analyser::resolvedName($name);

        if ($name->isQualified() || $name->isFullyQualified() || $graph?->function($resolved) instanceof SymbolRecord) {
            return $resolved;
        }

        return $name->getLast();
    }

    public function enterNode(Node $node): null
    {
        $this->root ??= $node;

        // A closure in the body has a scope of its own: its parameters, and what it can see of
        // the body's. Its declared parameter types are as reliable as a method's.
        if ($node instanceof Node\FunctionLike && $node !== $this->root) {
            $this->enclosing[] = $this->scope;
            $this->scope = $this->types->scopeFor($this->scope->classFqn, $this->scope->parentFqn, $node, $this->analysis->imports, $this->scope);
        }

        if ($node instanceof Node\Stmt) {
            $this->types->observeAnnotation($node, $this->scope, $this->analysis->imports);
        }

        if ($node instanceof Node\Expr\Assign) {
            $this->types->observeAssignment($node, $this->scope, $this->analysis->imports);
        }

        if ($node instanceof Node\Stmt\Foreach_) {
            $this->types->observeForeach($node, $this->scope, $this->analysis->imports);
        }

        $this->types->enterNarrowing($node, $this->scope, $this->analysis->imports);

        match (true) {
            $node instanceof Node\Expr\MethodCall,
            $node instanceof Node\Expr\NullsafeMethodCall => $this->methodCall($node),
            $node instanceof Node\Expr\PropertyFetch,
            $node instanceof Node\Expr\NullsafePropertyFetch => $this->propertyFetch($node),
            $node instanceof Node\Expr\StaticCall => $this->staticCall($node),
            $node instanceof Node\Expr\FuncCall => $this->functionCall($node),
            $node instanceof Node\Expr\New_ => $this->instantiation($node),
            default => null,
        };

        return null;
    }

    public function leaveNode(Node $node): null
    {
        $this->types->leaveNarrowing($node, $this->scope);

        if ($node instanceof Node\FunctionLike && $node !== $this->root) {
            $this->scope = array_pop($this->enclosing) ?? $this->scope;
        }

        return null;
    }

    /**
     * @return list<OutgoingCall>
     */
    public function calls(): array
    {
        return $this->calls;
    }

    private function methodCall(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall $call): void
    {
        if (! $call->name instanceof Node\Identifier) {
            $this->record($call, 'method call', null, Confidence::Textual, 'variable method name');

            return;
        }

        $receiver = $this->types->typeOf($call->var, $this->scope, $this->analysis->imports);
        $gate = $this->gateCheck($call, $call->name->toString(), false, $receiver->isKnown());

        if (! $receiver->isKnown()) {
            $this->record($call, 'method call', null, Confidence::Textual, $receiver->reason, gate: $gate);

            return;
        }

        $target = $this->types->targetOf($receiver, $call->name->toString());

        $this->record($call, 'method call', $target->fqn, $target->confidence, $target->reason, $receiver->fqn, $gate, $target->lands);
    }

    /**
     * A property read that runs a method: a relation read as an attribute, or an accessor. A
     * read of anything else is not a call, and one whose receiver is not known is not listed
     * either, or every `$x->y` in a body would be an unresolved call.
     */
    private function propertyFetch(Node\Expr\PropertyFetch|Node\Expr\NullsafePropertyFetch $fetch): void
    {
        if (! $fetch->name instanceof Node\Identifier) {
            return;
        }

        $receiver = $this->types->typeOf($fetch->var, $this->scope, $this->analysis->imports);
        $target = $receiver->isKnown() ? $this->types->propertyTarget($receiver, $fetch->name->toString()) : null;

        if ($target instanceof CallTarget) {
            $this->record($fetch, 'property fetch', $target->fqn, $target->confidence, $target->reason, $receiver->fqn, lands: $target->lands);
        }
    }

    private function staticCall(Node\Expr\StaticCall $call): void
    {
        if (! $call->class instanceof Node\Name || ! $call->name instanceof Node\Identifier) {
            $this->record($call, 'static call', null, Confidence::Textual, 'dynamic static call');

            return;
        }

        $keyword = $this->scope->resolveKeyword($call->class->toString());
        $named = $keyword instanceof ResolvedType ? null : $this->types->classType($call->class, $this->scope);
        $owner = $keyword instanceof ResolvedType ? $keyword->fqn : $named?->fqn;

        if ($owner === null) {
            $this->record($call, 'static call', null, Confidence::Textual, $keyword->reason ?? 'not a class name');

            return;
        }

        if ($named instanceof ResolvedType && $this->types->unknownGlobal($owner)) {
            $this->record($call, 'static call', null, Confidence::Textual, $this->types->whyNowhere($owner));

            return;
        }

        $target = $this->types->callTarget($owner, $call->name->toString(), $named->confidence ?? Confidence::Resolved, $named->reason ?? 'class name');
        $gate = Identifier::fold($owner) === Identifier::fold(self::GATE) ? $this->gateCheck($call, $call->name->toString(), true, true) : null;

        $this->record($call, 'static call', $target->fqn, $target->confidence, $target->reason, $owner, $gate, $target->lands);
    }

    /**
     * An authorization check with a literal ability and something to check it against. The
     * subject is a class written as `Order::class`, or the type of the value passed, or the
     * first element of an array of arguments. A receiver whose type is unknown leaves the
     * check `inferred`: `can()` is the framework's on a user, but any class may declare one.
     */
    private function gateCheck(Node\Expr\MethodCall|Node\Expr\NullsafeMethodCall|Node\Expr\StaticCall $call, string $method, bool $facade, bool $knownReceiver): ?GateCheck
    {
        $at = ($facade ? self::GATE_FACADE : self::GATE_METHODS)[strtolower($method)] ?? null;
        $args = $call->args;
        $ability = $at === null ? null : ($args[$at] ?? null);
        $subject = $at === null ? null : ($args[$at + 1] ?? null);

        // `$this->authorize($asset)`: what is not a string is the argument, and Laravel's
        // AuthorizesRequests guesses the ability from the calling method (`edit` is `update`).
        // ponytail: not modelled; resourceAbilityMap() and the caller's name would decide it.
        if (! $facade && in_array(strtolower($method), ['authorize', 'authorizeforuser'], true) && $ability instanceof Node\Arg && ! $subject instanceof Node\Arg && ! $ability->value instanceof Node\Scalar\String_ && ! $ability->unpack) {
            return new GateCheck(null, null, Confidence::Textual, 'an authorization check that names no ability, so Laravel guesses it from the calling method\'s name; which policy method runs is not followed');
        }

        // With nothing to check against, an ability is a gate defined by name, not a policy.
        if (! $ability instanceof Node\Arg || ! $subject instanceof Node\Arg) {
            return null;
        }

        if (! $ability->value instanceof Node\Scalar\String_) {
            return new GateCheck(null, null, Confidence::Textual, 'an authorization check whose ability is not a literal, so which policy method runs is not known');
        }

        $abilityName = $ability->value->value;

        $value = $subject->value instanceof Node\Expr\Array_ ? ($subject->value->items[0]->value ?? null) : $subject->value;
        $class = $value instanceof Node\Expr ? LiteralValue::className($value) : null;
        $type = match (true) {
            $class !== null => ResolvedType::resolvedBy($class, 'class name'),
            $value instanceof Node\Expr => $this->types->typeOf($value, $this->scope, $this->analysis->imports),
            default => ResolvedType::unknown('no subject'),
        };

        if (! $type->isKnown()) {
            return new GateCheck($abilityName, null, Confidence::Textual, sprintf('an authorization check for "%s" on something whose type is not known, so which policy runs is not known', $abilityName));
        }

        return new GateCheck(
            ability: $abilityName,
            subject: (string) $type->fqn,
            confidence: $knownReceiver ? $type->confidence : Confidence::Inferred,
            reason: $type->reason,
        );
    }

    private function functionCall(Node\Expr\FuncCall $call): void
    {
        if (! $call->name instanceof Node\Name) {
            $this->invocation($call);

            return;
        }

        // `clone($x, [...])` is PHP 8.5's clone with: the language, not a function.
        if (strtolower($call->name->toString()) === 'clone' && ! $call->name->isQualified() && ! $call->name->isFullyQualified()) {
            return;
        }

        $this->record($call, 'function call', self::functionCalled($call->name, $this->graph), Confidence::Resolved, 'function name');
    }

    /**
     * A value called as though it were a function is a call to `__invoke` on its class, and
     * when the value's type is written down there is nothing dynamic about it. The call site
     * writes no method name at all, which is exactly why a textual search cannot find it.
     */
    private function invocation(Node\Expr\FuncCall $call): void
    {
        // `(fn (Holder $h) => …)($x)`: the closure's own calls are read where it is written.
        if ($call->name instanceof Node\Expr\Closure || $call->name instanceof Node\Expr\ArrowFunction) {
            return;
        }

        $receiver = $this->types->typeOf($call->name, $this->scope, $this->analysis->imports);

        if (! $receiver->isKnown()) {
            $this->record($call, 'function call', null, Confidence::Textual, 'dynamic function name');

            return;
        }

        if (strcasecmp((string) $receiver->fqn, 'Closure') === 0) {
            $receiver->callable === null
                ? $this->record($call, 'invoke', null, Confidence::Textual, 'a closure whose target is not known')
                : $this->record($call, 'invoke', $receiver->callable, $receiver->confidence, 'calls the first-class callable it holds');

            return;
        }

        $this->record($call, 'invoke', $receiver->fqn.'::__invoke', $receiver->confidence, $receiver->reason);
    }

    private function instantiation(Node\Expr\New_ $new): void
    {
        if (! $new->class instanceof Node\Name) {
            $this->record($new, 'new', null, Confidence::Textual, 'variable class name');

            return;
        }

        $class = Analyser::resolvedName($new->class);
        $aliased = $this->types->aliased($class);

        $this->record($new, 'new', ($aliased->fqn ?? $class).'::__construct', $aliased->confidence ?? Confidence::Resolved, $aliased->reason ?? 'class name');
    }

    private function record(Node $node, string $kind, ?string $target, Confidence $confidence, string $reason, ?string $receiver = null, ?GateCheck $gate = null, ?string $lands = null): void
    {
        $start = $node->getStartFilePos();
        $end = $node->getEndFilePos();
        $source = $start < 0 || $end < $start ? '' : $this->analysis->file->slice($start, $end);
        $flat = trim((string) preg_replace('/\s+/', ' ', $source));
        $site = Analyser::site($node);
        $position = $site->getStartFilePos();

        $this->calls[] = new OutgoingCall(
            path: $this->analysis->file->displayPath,
            line: $site->getStartLine(),
            column: $position < 0 ? 1 : $this->analysis->file->columnAt($position),
            kind: $kind,
            target: $target,
            confidence: $confidence,
            reason: $reason,
            snippet: strlen($flat) <= 90 ? $flat : mb_strcut($flat, 0, 90, 'UTF-8').'…',
            receiver: $receiver,
            gate: $gate,
            lands: $lands,
        );
    }
}
