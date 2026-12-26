<?php

declare(strict_types=1);

namespace STS\Keep\Shell;

use Closure;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\StringInput;

/** Reads the lines someone types, with editing, history and completion when the terminal has them. */
final readonly class Lines
{
    private bool $terminal;

    /**
     * @param  resource  $stream
     * @param  Closure(string): list<string>  $complete  what the last word before the cursor could become
     */
    public function __construct(private mixed $stream, private Closure $complete)
    {
        $this->terminal = $stream === STDIN && function_exists('readline');
    }

    /** The next line, or null at the end. The history is never saved. */
    public function read(string $prompt): ?string
    {
        if (! $this->terminal) {
            $line = fgets($this->stream);

            return $line === false ? null : trim($line);
        }

        readline_completion_function($this->suggest(...));

        // Some PHP builds for macOS look for the terminal's settings in the wrong place, and complain.
        $help = PHP_OS_FAMILY === 'Darwin' && getenv('TERMINFO') === false;
        $help && putenv('TERMINFO=/usr/share/terminfo');
        $line = readline($prompt);
        $help && putenv('TERMINFO');

        if ($line === false) {
            return null;
        }

        if (trim($line) !== '' && self::remembers($line)) {
            readline_add_history($line);
        }

        return trim($line);
    }

    /**
     * Whether a line may be in the history. People sometimes type a value after the key, though set
     * doesn't take one, so no line that sets something is.
     */
    public static function remembers(string $line): bool
    {
        try {
            // The words as Keep reads them, because "\x73et" also means set.
            $read = (new StringInput($line))->getRawTokens();
        } catch (InvalidArgumentException) {
            return false;
        }

        $typed = preg_split('/\s+/', str_replace(['"', "'", '\\'], '', $line)) ?: [];

        return array_intersect(['set', 'se'], array_map(strtolower(...), [...$read, ...$typed])) === [];
    }

    /** @return list<string> */
    private function suggest(string $word): array
    {
        $line = readline_info('line_buffer');
        $end = readline_info('point');
        $line = is_string($line) ? substr($line, 0, is_int($end) ? $end : null) : '';
        $typed = (string) strrchr(" {$line}", ' ');

        // The terminal also splits words at characters such as =, so give back only the part it asked about.
        $before = strlen(substr($typed, 1)) - strlen($word);

        return array_map(fn (string $suggestion) => substr($suggestion, max(0, $before)), ($this->complete)($line));
    }
}
