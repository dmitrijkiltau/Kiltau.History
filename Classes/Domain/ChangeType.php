<?php

declare(strict_types=1);

namespace Kiltau\History\Domain;

enum ChangeType: string
{
    /** before/after: array{value: mixed, type: string}|null */
    case Property = 'property';
    /** before/after: list<string> with the node aggregate ids of the targets */
    case Reference = 'reference';
    /** before/after: array{id: string, label: string|null}|null */
    case Parent = 'parent';
    /** before/after: string|null */
    case NodeType = 'nodeType';
    /** before/after: string|null */
    case Name = 'name';
    /** before/after: string|null */
    case Tag = 'tag';
}
