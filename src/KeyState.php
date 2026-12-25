<?php

declare(strict_types=1);

namespace STS\Keep;

enum KeyState: string
{
    case Set = 'set';
    case Inherited = 'inherited';
    case Missing = 'missing';
    /** No value, and none is needed. */
    case Unset = 'unset';
    /** This login can't tell. */
    case Locked = 'locked';
}
