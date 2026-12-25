<?php

declare(strict_types=1);

namespace STS\Keep\Tests\Support;

use Laravel\Prompts\Prompt;
use STS\Keep\Application;
use STS\Keep\Cloud\Client;
use STS\Keep\Keep;
use STS\Keep\Project;
use STS\Keep\Stores\StoreFactory;
use Symfony\Component\Console\Input\StringInput;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\ConsoleSectionOutput;
use Symfony\Component\Console\Output\OutputInterface;

/** Runs commands the way bin/keep does, against stores in memory unless given others. */
final class Console
{
    public MemoryStores $stores;

    public string $out = '';

    public string $err = '';

    public function __construct(public string $directory, private readonly ?StoreFactory $factory = null, private readonly ?Client $cloud = null)
    {
        $this->stores = new MemoryStores;
    }

    /** @param list<string>|null $keys what a person types; null means nobody is there */
    public function run(string $command, ?string $stdin = null, ?array $keys = null): int
    {
        $input = new StringInput($command);
        $input->setInteractive($keys !== null);

        $stream = fopen('php://memory', 'r+');
        fwrite($stream, $stdin ?? '');
        rewind($stream);
        $input->setStream($stream);

        if ($keys !== null) {
            Prompt::fake($keys);
        }

        $output = new class extends BufferedOutput implements ConsoleOutputInterface
        {
            private OutputInterface $error;

            public function getErrorOutput(): OutputInterface
            {
                return $this->error ??= new BufferedOutput;
            }

            public function setErrorOutput(OutputInterface $error): void
            {
                $this->error = $error;
            }

            public function section(): ConsoleSectionOutput
            {
                throw new \LogicException('Not used.');
            }
        };

        $application = new Application($this->keep());
        $application->setAutoExit(false);
        $code = $application->run($input, $output);

        $this->out = $output->fetch();
        $error = $output->getErrorOutput();
        $this->err = $error instanceof BufferedOutput ? $error->fetch() : '';

        return $code;
    }

    public function keep(): Keep
    {
        return new Keep($this->directory, $this->factory ?? $this->stores, $this->cloud ?? FakeCloud::unreachable());
    }

    public function project(): Project
    {
        return Project::find($this->directory);
    }
}
