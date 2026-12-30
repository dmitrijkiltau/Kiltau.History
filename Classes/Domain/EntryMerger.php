<?php

declare(strict_types=1);

namespace Kiltau\History\Domain;

use Neos\Flow\Annotations as Flow;

/**
 * Reduces the entries of one changeset to what an editor would call a change:
 * several edits of a node become one, and edits that cancel each other out disappear, like hiding and showing it again.
 */
#[Flow\Proxy(false)]
final class EntryMerger
{
    /**
     * @param iterable<Entry> $entries entries of one changeset, oldest first
     * @return list<Entry>
     */
    public static function merge(iterable $entries): array
    {
        /** @var array<int,Entry> $merged */
        $merged = [];
        /** @var array<string,int> $editTargets position of the entry that later edits are merged into */
        $editTargets = [];
        /** @var array<string,int> $moveTargets */
        $moveTargets = [];
        /** @var array<string,int> $visibilityToggles position of a hiding or showing that may still be undone */
        $visibilityToggles = [];

        foreach ($entries as $entry) {
            $key = json_encode([$entry->nodeAggregateId, array_keys($entry->dimensions), $entry->authorId], JSON_THROW_ON_ERROR);
            $target = match ($entry->kind) {
                EntryKind::Changed => $editTargets[$key] ?? null,
                EntryKind::Moved => $moveTargets[$key] ?? null,
                default => null,
            };
            if ($target !== null) {
                $merged[$target] = $merged[$target]->kind === EntryKind::Created && $entry->kind === EntryKind::Moved
                    // where a new node was before it was published is of no interest
                    ? $merged[$target]->mergedWith($entry->withChanges([]))
                    : $merged[$target]->mergedWith($entry);
                continue;
            }

            $isVisibilityToggle = in_array($entry->kind, [EntryKind::Hidden, EntryKind::Shown], true);
            // of the same node, so the one before can only be the opposite
            if ($isVisibilityToggle && isset($visibilityToggles[$key])) {
                unset($merged[$visibilityToggles[$key]], $visibilityToggles[$key]);
                continue;
            }

            $merged[] = $entry;
            $position = array_key_last($merged);
            if ($isVisibilityToggle) {
                $visibilityToggles[$key] = $position;
            }
            if (in_array($entry->kind, [EntryKind::Created, EntryKind::Translated, EntryKind::Changed], true)) {
                $editTargets[$key] = $position;
            }
            if (in_array($entry->kind, [EntryKind::Created, EntryKind::Moved], true)) {
                $moveTargets[$key] = $position;
            }
        }

        $result = [];
        foreach ($merged as $entry) {
            $entry = $entry->withChanges(array_values(array_filter(
                $entry->changes,
                static fn (Change $change) => $change->hasEffect()
            )));
            if ($entry->kind === EntryKind::Changed && $entry->changes === []) {
                continue;
            }
            $result[] = $entry;
        }
        return $result;
    }
}
