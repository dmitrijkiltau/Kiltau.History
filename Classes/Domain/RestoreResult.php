<?php

declare(strict_types=1);

namespace Kiltau\History\Domain;

/**
 * The outcome of restoring an old value. Each case has a message with the id "restore.<value>".
 */
enum RestoreResult: string
{
    case Restored = 'restored';
    /** The type was restored, but not every value that was lost with it, because a file no longer exists */
    case RestoredPartly = 'restoredPartly';
    case AlreadyRestored = 'alreadyRestored';
    /** The workspace of the user has another value than the live site, which restoring would overwrite */
    case HasOwnChange = 'hasOwnChange';
    case NodeMissing = 'nodeMissing';
    /** The old value refers to a file or page that no longer exists */
    case TargetMissing = 'targetMissing';
    case NotRestorable = 'notRestorable';
    /** The old type cannot be used where the node is now */
    case TypeNotAllowed = 'typeNotAllowed';
    /** The node has content that the old type does not allow, which restoring would delete */
    case ContentNotAllowed = 'contentNotAllowed';
    case Denied = 'denied';
    case Failed = 'failed';
}
