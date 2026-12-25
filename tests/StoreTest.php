<?php

use STS\Keep\Tests\Support\MemoryStore;
use STS\Keep\Tests\Support\StoreContract;

StoreContract::verify('memory', fn () => new MemoryStore);
