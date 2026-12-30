<?php

declare(strict_types=1);

namespace Kiltau\History\Service;

/**
 * How much of a node's history the current user may see
 */
enum NodeVisibility
{
    case Everything;
    /** The content no longer exists, so its values are for administrators only */
    case WithoutValues;
    /** The user is not allowed to read the node */
    case Nothing;
}
