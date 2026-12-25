<?php

declare(strict_types=1);

namespace STS\Keep;

use Composer\InstalledVersions;
use Symfony\Component\Console\Application as Console;

final class Application extends Console
{
    public function __construct()
    {
        parent::__construct('Keep', InstalledVersions::getPrettyVersion('stechstudio/keep') ?? 'dev');
    }
}
