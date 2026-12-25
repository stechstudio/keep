<?php

declare(strict_types=1);

namespace STS\Keep\Exceptions;

/** The environment can't be deployed, because required keys have no value. */
final class MissingKeys extends KeepException {}
