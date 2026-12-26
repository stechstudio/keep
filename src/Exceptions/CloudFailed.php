<?php

declare(strict_types=1);

namespace STS\Keep\Exceptions;

/** Laravel Cloud answered with an error, or couldn't be reached. */
final class CloudFailed extends KeepException {}
