<?php

declare(strict_types=1);

namespace Kiltau\History\Domain;

/**
 * The outcome of restoring an old value. Each case has a message with the id "restore.<value>".
 */
enum RestoreResult: string
{
    case Restored = 'restored';
    case AlreadyRestored = 'alreadyRestored';
    /** The workspace of the user has another value than the live site, which restoring would overwrite */
    case HasOwnChange = 'hasOwnChange';
    case NodeMissing = 'nodeMissing';
    /** The old value refers to a file or page that no longer exists */
    case TargetMissing = 'targetMissing';
    case NotRestorable = 'notRestorable';
    case Denied = 'denied';
    case Failed = 'failed';
}
