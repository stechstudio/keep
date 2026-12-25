<?php

declare(strict_types=1);

namespace STS\Keep\Shell;

use STS\Keep\Application;
use STS\Keep\Keep;
use Symfony\Component\Console\Exception\InvalidArgumentException;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;

/** Finishes what someone types, with the same suggestions that keep completion gives bash, zsh and fish. */
final readonly class Completer
{
    public function __construct(private Keep $keep) {}

    /**
     * @param  string  $line  everything before the cursor
     * @return list<string> what the last word could become
     */
    public function complete(string $line): array
    {
        try {
            $words = (new StringInput($line))->getRawTokens();
        } catch (InvalidArgumentException) {
            return [];
        }

        $newWord = $line === '' || str_ends_with($line, ' ');
        $word = $newWord ? '' : (string) end($words);
        $output = new BufferedOutput;

        $application = new Application($this->keep);
        $application->addShellCommands();
        $application->setAutoExit(false);
        $application->run(new ArrayInput([
            'command' => '_complete',
            '--shell' => 'bash',
            '--api-version' => '1',
            '--current' => (string) (count($words) + ($newWord ? 1 : 0)),
            '--input' => ['keep', ...$words],
        ]), $output);

        // For --env=st, the suggestions are only the part after the equals sign.
        $option = preg_match('/^--[a-z-]+=/', $word, $found) === 1 ? $found[0] : '';
        $suggestions = array_map(fn (string $suggestion) => $option.$suggestion, array_filter(explode("\n", trim($output->fetch()))));

        return array_values(array_filter($suggestions, fn (string $suggestion) => str_starts_with($suggestion, $word)));
    }
}
