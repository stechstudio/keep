<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\Exceptions\CommandFailed;
use STS\Keep\Stores\Aws\AccessTemplate;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

#[AsCommand('access:template', 'Print the AWS template with the encryption keys and access policies')]
final class AccessTemplateCommand extends Command
{
    protected function configure(): void
    {
        $this->addOption('region', null, InputOption::VALUE_REQUIRED, 'The region, if the project uses several')
            ->addOption('account', null, InputOption::VALUE_REQUIRED, 'The AWS account, if the project uses several');
    }

    protected function handle(): int
    {
        $project = $this->keep->project();

        if ($project->store === 'sops') {
            throw new CommandFailed('This project uses SOPS, so there is nothing to set up in AWS. Share an environment with keep grant.');
        }

        $all = AccessTemplate::forProject($project);
        $region = $this->input->getOption('region');
        $account = $this->input->getOption('account');

        $matches = array_values(array_filter($all, fn (AccessTemplate $template) => ($region === null || $template->region === $region)
            && ($account === null || $template->account === $account)));

        if (count($matches) !== 1) {
            throw new CommandFailed("Deploy one template for each of these, and choose one at a time:\n".implode("\n", array_map($this->options(...), $all)));
        }

        [$template] = $matches;
        $file = "keep-{$template->region}.json";

        $this->line(json_encode($template->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        $this->note(implode("\n", [
            'Covers: '.implode(', ', $template->environments).'.',
            "Save this as {$file}, then deploy it with a login that can manage access in AWS:",
            "aws cloudformation deploy --stack-name keep-{$project->app} --template-file {$file} --region {$template->region} --capabilities CAPABILITY_NAMED_IAM",
        ]));

        return self::SUCCESS;
    }

    private function options(AccessTemplate $template): string
    {
        return "  --region={$template->region}".($template->account === null ? '' : " --account={$template->account}")
            .'  ('.implode(', ', $template->environments).')';
    }
}
