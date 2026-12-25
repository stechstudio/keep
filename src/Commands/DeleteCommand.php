<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('delete', 'Delete a value')]
final class DeleteCommand extends Command
{
    protected function configure(): void
    {
        $this->addArgument('key', InputArgument::REQUIRED, 'The key to delete')
            ->addEnvironmentOption()
            ->addYesOption()
            ->addOption('everywhere', null, InputOption::VALUE_NONE, 'Delete it from every environment and from keep.json');
    }

    protected function handle(): int
    {
        $key = (string) $this->input->getArgument('key');

        if ($this->input->getOption('everywhere')) {
            return $this->deleteEverywhere($key);
        }

        $environment = $this->environment();

        $this->note("Deleting also removes the earlier values, so keep restore can't bring it back.");
        $this->confirmProtected($environment, "delete [{$key}]");

        $environment->delete($key);

        $this->note("Deleted [{$key}] from [{$environment->name()}].");

        return self::SUCCESS;
    }

    private function deleteEverywhere(string $key): int
    {
        $this->note("Deleting also removes the earlier values, so keep restore can't bring it back.");
        $this->confirmByTyping($key, "This deletes [{$key}] from every environment", 'continue');

        $locked = $this->keep->deleteEverywhere($key);

        if ($locked !== []) {
            $this->fail("You can't open [".implode('], [', $locked)."], so [{$key}] may still be there. It's gone from the rest, and keep.json still lists it.");

            return self::FAILURE;
        }

        $this->note("Deleted [{$key}] everywhere. Commit the change to keep.json.");

        return self::SUCCESS;
    }
}
