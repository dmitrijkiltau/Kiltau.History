<?php

declare(strict_types=1);

namespace Kiltau\History\Domain;

enum EntryKind: string
{
    case Created = 'created';
    case Translated = 'translated';
    case Changed = 'changed';
    case Moved = 'moved';
    case TypeChanged = 'type_changed';
    case Renamed = 'renamed';
    case Deleted = 'deleted';
    case Restored = 'restored';
    case Hidden = 'hidden';
    case Shown = 'shown';
    case Tagged = 'tagged';
    case Untagged = 'untagged';
    /** Final removal of a node that an editor had already deleted */
    case Purged = 'purged';
    /** Changes to the content repository itself, e.g. its dimensions */
    case Structure = 'structure';

    /**
     * Technical entries are side effects an editor did not cause directly. The module hides them by default.
     */
    public function isTechnical(bool $nodeIsTethered): bool
    {
        return match ($this) {
            self::Purged, self::Structure => true,
            self::Created, self::Translated, self::Deleted => $nodeIsTethered,
            default => false,
        };
    }
}
