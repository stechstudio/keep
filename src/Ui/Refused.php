<?php

declare(strict_types=1);

namespace STS\Keep\Ui;

use RuntimeException;

/** Says no to a request, with an HTTP status. */
final class Refused extends RuntimeException
{
    /** @param string|null $reason lets the page react, for example by asking for a name to be typed */
    public function __construct(public readonly int $status, string $message = 'Bad request.', public readonly ?string $reason = null)
    {
        parent::__construct($message);
    }
}
