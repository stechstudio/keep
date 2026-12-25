<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\Cloud\Push;
use STS\Keep\Exceptions\CommandFailed;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('push', 'Send an environment to Laravel Cloud, or stop if a required key has no value')]
final class PushCommand extends Command
{
    protected function configure(): void
    {
        $this->addEnvironmentOption()
            ->addOption('prune', null, InputOption::VALUE_NONE, "Also remove keys that Keep doesn't have")
            ->addOption('dry-run', null, InputOption::VALUE_NONE, 'Only show what would change')
            ->addYesOption();
    }

    protected function handle(): int
    {
        $environment = $this->environment();
        $name = $environment->name();
        $prune = (bool) $this->input->getOption('prune');

        $link = $environment->definition->cloud
            ?? throw new CommandFailed("[{$name}] isn't connected to Laravel Cloud. Add this to it in keep.json: \"cloud\": {\"app\": \"my-app\", \"environment\": \"production\"}");

        $values = $environment->deployableValues();
        $push = Push::plan($this->keep->cloud, $link, $values);
        $where = "[{$link->app->value}/{$link->environment->value}] in Laravel Cloud";

        $this->note("Laravel Cloud app {$push->destination()}");

        array_map(fn (string $key) => $this->line("Add {$key}"), array_keys($push->added));
        array_map(fn (string $key) => $this->line("Change {$key}"), array_keys($push->changed));

        if ($prune) {
            array_map(fn (string $key) => $this->line("Remove {$key}"), $push->extra);
        } elseif ($push->extra !== []) {
            $this->note("Left alone, because Keep doesn't have them: ".implode(', ', $push->extra).'. Remove them with --prune.');
        }

        if ($push->changesNothing($prune)) {
            $this->note("{$where} already matches [{$name}].");

            return self::SUCCESS;
        }

        $push->ensureItFits();

        if ($this->input->getOption('dry-run')) {
            $this->note('Nothing was changed.');

            return self::SUCCESS;
        }

        if ($prune && $push->extra !== []) {
            $this->confirmByTyping($name, 'This removes values that may not exist anywhere else', 'continue');
        } else {
            $this->confirmProtected($environment, "change {$where}");
        }

        $push->apply($prune);

        $this->note("Sent [{$name}] to {$where}. Deploy there for the app to use it.");

        return self::SUCCESS;
    }
}
