<?php

declare(strict_types=1);

namespace STS\Keep\Ui;

use STS\Keep\Exceptions\CommandFailed;
use Symfony\Component\Process\Process;

/**
 * Opens an address that holds a token.
 *
 * Every user of a computer can see the arguments of every program, so the address can't be one of them.
 * The browser opens a private file that sends it there instead.
 */
final class Browser
{
    private ?string $file = null;

    /** Linux browsers often can't open a private file, so there the person follows the printed address. */
    public static function available(): bool
    {
        return PHP_OS_FAMILY === 'Darwin';
    }

    public function open(string $address): void
    {
        $this->file = sys_get_temp_dir().'/keep-'.bin2hex(random_bytes(8)).'.html';
        $before = umask(0077);

        try {
            $written = @file_put_contents($this->file, "<!doctype html><title>Keep</title><meta http-equiv=\"refresh\" content=\"0;url={$address}\">");
        } finally {
            umask($before);
        }

        if ($written === false) {
            throw new CommandFailed("Can't write to [{$this->file}]. Add --no-open and open the address yourself.");
        }

        (new Process(['open', $this->file]))->run();
    }

    public function forget(): void
    {
        if ($this->file !== null) {
            @unlink($this->file);
            $this->file = null;
        }
    }
}
