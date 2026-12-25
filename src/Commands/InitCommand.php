<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\Exceptions\CommandFailed;
use STS\Keep\Project;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Input\InputOption;

use function Laravel\Prompts\select;
use function Laravel\Prompts\text;

#[AsCommand('init', 'Set up Keep in this project')]
final class InitCommand extends Command
{
    private const STORES = [
        'aws-ssm' => 'AWS Parameter Store (about $1 a month for each environment)',
        'aws-secrets-manager' => 'AWS Secrets Manager (about $1 a month for each environment, plus $0.40 for each key in it)',
    ];

    protected function configure(): void
    {
        $this->addOption('app', null, InputOption::VALUE_REQUIRED, 'A short name for the app')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Where to keep secrets: '.implode(' or ', Project::STORES))
            ->addOption('region', null, InputOption::VALUE_REQUIRED, 'The AWS region')
            ->addOption('account', null, InputOption::VALUE_REQUIRED, 'The AWS account ID. Defaults to the one you are signed in to')
            ->addOption('environments', null, InputOption::VALUE_REQUIRED, 'The environments, separated by commas');
    }

    protected function handle(): int
    {
        $directory = $this->keep->directory;

        if (is_file($directory.'/'.Project::FILE)) {
            throw new CommandFailed('This project already has a '.Project::FILE.'.');
        }

        $app = $this->answer('app', fn () => text('What should Keep call this app?', default: $this->suggestedName(), required: true, hint: 'It becomes part of every secret\'s name and is hard to change later.'));
        $store = $this->answer('store', fn () => (string) select('Where do you want to keep secrets?', self::STORES));

        if ($store === 'sops') {
            throw new CommandFailed('SOPS is not available yet. Choose from: '.implode(', ', Project::STORES).'.');
        }

        $region = $this->answer('region', fn () => text('Which AWS region?', default: getenv('AWS_REGION') ?: getenv('AWS_DEFAULT_REGION') ?: 'us-east-1', required: true));
        $environments = $this->input->getOption('environments')
            ?? ($this->interactive() ? text('Which environments?', default: 'local, staging, production', required: true) : 'local,staging,production');

        $needs = $this->keep->stores->needs();
        $account = $this->input->getOption('account') ?? ($needs === null ? $this->keep->stores->accountId($app, $region) : null);

        Project::create($directory, array_filter([
            'app' => $app,
            'store' => $store,
            'region' => $region,
            'account' => $account,
        ]) + [
            'environments' => $this->environments($environments),
            'keys' => (object) [],
        ]);

        $this->explain($store, $account, $needs);

        return self::SUCCESS;
    }

    /** @param callable(): string $ask */
    private function answer(string $option, callable $ask): string
    {
        $given = $this->input->getOption($option);

        return match (true) {
            is_string($given) && $given !== '' => $given,
            $this->interactive() => $ask(),
            default => throw new CommandFailed("Add --{$option}."),
        };
    }

    /** @return array<string, object> */
    private function environments(string $names): array
    {
        $environments = [];

        foreach (array_filter(array_map(trim(...), explode(',', $names))) as $name) {
            $environments[$name] = (object) (str_starts_with($name, 'production') ? ['protected' => true] : []);
        }

        return $environments;
    }

    private function suggestedName(): string
    {
        return trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(basename($this->keep->directory))), '-');
    }

    private function explain(string $store, ?string $account, ?string $needs): void
    {
        $this->note('Wrote '.Project::FILE.'. Commit it: it holds names and settings, never secrets.');

        $this->note('AWS charges about $1 a month for each environment\'s encryption key'.($store === 'aws-secrets-manager'
            ? ', plus about $0.40 a month for each secret in it.'
            : '.'));

        $this->note($account === null
            ? "Keep couldn't tell which AWS account you use. Add \"account\" to ".Project::FILE.' so nobody can use the wrong one by mistake.'
            : "Keep will only use AWS account {$account}. If an environment lives in another one, give it its own \"account\".");

        $steps = array_filter([
            $needs,
            'vendor/bin/keep access:template, then deploy the template it prints',
            'vendor/bin/keep import .env --env=local',
        ]);

        $this->note("Next:\n".implode("\n", array_map(fn (int $n, string $step) => "  {$n}. {$step}", range(1, count($steps)), $steps)));
    }
}
