<?php

declare(strict_types=1);

namespace STS\Keep\Exceptions;

/** This login isn't allowed to open the environment. */
final class Locked extends KeepException {}
