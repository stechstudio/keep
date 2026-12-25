<?php

declare(strict_types=1);

namespace STS\Keep\Stores\Aws;

use STS\Keep\Exceptions\KeepException;

/** Secrets Manager won't use a secret as it is, usually because it's waiting to be deleted. */
final class UnusableSecret extends KeepException {}
