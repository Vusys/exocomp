<?php

declare(strict_types=1);

namespace Vusys\Exocomp\Project;

/**
 * A short name that more than one class carries. Still exit 1, but it names the candidates,
 * and the commands that reword a miss pass it through as it is.
 */
final class AmbiguousName extends SymbolNotFound
{
    /**
     * @param  list<string>  $names
     */
    public function __construct(string $address, array $names)
    {
        parent::__construct($address, sprintf(
            '"%s" is ambiguous — it is declared as %s%s',
            $address,
            implode(', ', array_slice($names, 0, 3)),
            count($names) > 3 ? sprintf(' and %d more — try: exocomp locate %s', count($names) - 3, $address) : '',
        ));
    }
}
