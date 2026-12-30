<?php

declare(strict_types=1);

namespace Kiltau\History\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * The property values that were lost when the type of a node was changed, because the new type does not have them.
 */
#[Flow\Proxy(false)]
final class DroppedValues
{
    /**
     * @param list<Change> $changes what else was changed on the node along with its type
     * @param list<string> $previousPropertyNames properties of the type to go back to
     * @param list<string> $currentPropertyNames properties of the type the node has now
     * @return array<string,array{value: mixed, type: string}> the values to write once the node has its old type again
     */
    public static function of(array $changes, array $previousPropertyNames, array $currentPropertyNames): array
    {
        $values = [];
        foreach ($changes as $change) {
            if ($change->type === ChangeType::Property
                && $change->before !== null
                && in_array($change->name, $previousPropertyNames, true)
                // a property of both types was not dropped, it is restored on its own
                && !in_array($change->name, $currentPropertyNames, true)
            ) {
                $values[$change->name] = $change->before;
            }
        }
        return $values;
    }
}
