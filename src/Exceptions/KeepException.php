<?php

declare(strict_types=1);

namespace STS\Keep\Exceptions;

use RuntimeException;

/** A problem we can explain to the person running Keep. Never put a secret value in the message. */
abstract class KeepException extends RuntimeException {}
