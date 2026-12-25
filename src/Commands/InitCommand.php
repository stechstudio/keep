<?php

declare(strict_types=1);

namespace STS\Keep\Commands;

use STS\Keep\Exceptions\CommandFailed;
use STS\Keep\Project;
use STS\Keep\Stores\Sops\Key;
use STS\Keep\Stores\Sops\Recipients;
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
        'sops' => 'Encrypted files in git, with SOPS (free)',
    ];

    protected function configure(): void
    {
        $this->addOption('app', null, InputOption::VALUE_REQUIRED, 'A short name for the app')
            ->addOption('store', null, InputOption::VALUE_REQUIRED, 'Where to keep secrets: '.implode(' or ', Project::STORES))
            ->addOption('region', null, InputOption::VALUE_REQUIRED, 'The AWS region')
            ->addOption('account', null, InputOption::VALUE_REQUIRED, 'The AWS account ID. Defaults to the one you are signed in to')
            ->addOption('public-key', null, InputOption::VALUE_REQUIRED, 'Your age public key, for SOPS. Defaults to the one on this machine')
            ->addOption('environments', null, InputOption::VALUE_REQUIRED, 'The environments, separated by commas');
    }

    protected function handle(): int
    {
        if (is_file($this->keep->directory.'/'.Project::FILE)) {
            throw new CommandFailed('This project already has a '.Project::FILE.'.');
        }

        $app = $this->answer('app', fn () => text('What should Keep call this app?', default: $this->suggestedName(), required: true, hint: 'It becomes part of every secret\'s name and is hard to change later.'));
        $store = $this->answer('store', fn () => (string) select('Where do you want to keep secrets?', self::STORES));

        $steps = $store === 'sops' ? $this->useSops($app) : $this->useAws($app, $store);
        $steps[] = 'vendor/bin/keep import .env --env=local';

        $this->note("Next:\n".implode("\n", array_map(fn (int $n, string $step) => "  {$n}. {$step}", range(1, count($steps)), $steps)));

        return self::SUCCESS;
    }

    /** @return list<string> what to do next */
    private function useAws(string $app, string $store): array
    {
        $region = $this->answer('region', fn () => text('Which AWS region?', default: getenv('AWS_REGION') ?: getenv('AWS_DEFAULT_REGION') ?: 'us-east-1', required: true));
        $environments = $this->environments();
        $needs = $this->keep->stores->needs($store);
        $account = $this->input->getOption('account') ?? ($needs === null ? $this->keep->stores->accountId($app, $region) : null);

        $this->create(array_filter(['app' => $app, 'store' => $store, 'region' => $region, 'account' => $account]), $environments);

        $this->note('Wrote '.Project::FILE.'. Commit it: it holds names and settings, never secrets.');

        $this->note('AWS charges about $1 a month for each environment\'s encryption key'.($store === 'aws-secrets-manager'
            ? ', plus about $0.40 a month for each secret in it.'
            : '.'));

        $this->note($account === null
            ? "Keep couldn't tell which AWS account you use. Add \"account\" to ".Project::FILE.' so nobody can use the wrong one by mistake.'
            : "Keep will only use AWS account {$account}. If an environment lives in another one, give it its own \"account\".");

        return [
            ...$needs === null ? [] : [$needs],
            'vendor/bin/keep access:template, then deploy the template it prints',
        ];
    }

    /** @return list<string> what to do next */
    private function useSops(string $app): array
    {
        // It could name people nobody remembers, and they would get to read everything.
        if (is_file($this->keep->directory.'/'.Recipients::FILE)) {
            throw new CommandFailed('There is no '.Project::FILE.' here, but there is a '.Recipients::FILE.', which says who can open secrets. If this project used Keep before, bring '.Project::FILE.' back from git. To start over, move the .keep folder away first.');
        }

        $environments = $this->environments();
        $publicKey = $this->input->getOption('public-key')
            ?? Key::publicKeyHere()
            ?? ($this->interactive() ? text('What is your age public key?', placeholder: 'age1…', hint: "It's safe to share. Leave this empty if you don't have one yet.") : '');

        $recipients = Recipients::load($this->keep->directory);

        foreach ($publicKey === '' ? [] : array_keys($environments) as $environment) {
            $recipients = $recipients->with($environment, $publicKey, null);
        }

        $this->create(['app' => $app, 'store' => 'sops'], $environments);

        $needs = $this->keep->stores->needs('sops');
        $steps = $needs === null ? [] : [$needs];

        if ($publicKey === '') {
            $this->note('Wrote '.Project::FILE.'. Commit it: it holds names and settings, never secrets.');

            $file = str_replace((string) getenv('HOME'), '$HOME', Key::defaultFile());
            $steps[] = 'Install age (https://github.com/FiloSottile/age), then create your key: mkdir -p "'.dirname($file).'" && age-keygen -o "'.$file.'"';

            foreach (array_keys($environments) as $environment) {
                $steps[] = "vendor/bin/keep grant {$environment} <your public key>";
            }
        } else {
            $recipients->save();
            $this->note('Wrote '.Project::FILE.' and '.Recipients::FILE.". Commit both. Only you can open the environments so far, with {$publicKey}.");
            $this->note("Back up your private key. Without it, nobody can open these secrets until you've added someone else.");
        }

        $this->note('Require a review for changes in .keep/: anyone who can push can replace a secret, even one they can\'t read.');

        return $steps;
    }

    /**
     * @param  array<string, string>  $settings
     * @param  array<string, object>  $environments
     */
    private function create(array $settings, array $environments): void
    {
        Project::create($this->keep->directory, $settings + ['environments' => $environments, 'keys' => (object) []]);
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
    private function environments(): array
    {
        $names = $this->input->getOption('environments')
            ?? ($this->interactive() ? text('Which environments?', default: 'local, staging, production', required: true) : 'local,staging,production');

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
}
