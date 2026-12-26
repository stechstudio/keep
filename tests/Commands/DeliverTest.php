<?php

use STS\Keep\EnvFile;
use STS\Keep\Tests\Support\Console;

beforeEach(function () {
    $this->directory = projectDirectory(['keys' => ['A' => (object) [], 'B' => (object) []]]);
    $this->console = new Console($this->directory);
    $this->store = fn (string $environment) => $this->console->stores->store($environment);
    $this->file = $this->directory.'/.env';
    ($this->store)('production')->set('A', 'shared');
});

afterEach(fn () => putenv('KEEP_ENV'));

describe('export', function () {
    beforeEach(fn () => $this->export = fn (string $options = '', ?array $keys = null) => $this->console->run("export --env=production-us --to={$this->file} {$options}", keys: $keys));

    it('writes the values of an environment and its parent', function () {
        ($this->store)('production-us')->set('B', "two\nlines \$HOME");

        expect(($this->export)())->toBe(0)
            ->and(EnvFile::parse(file_get_contents($this->file)))->toBe(['A' => 'shared', 'B' => "two\nlines \$HOME"])
            ->and(fileperms($this->file) & 0777)->toBe(0600)
            ->and($this->console->out.$this->console->err)->not->toContain('shared');
    });

    it('needs a file to write to', function () {
        expect($this->console->run('export --env=production-us'))->toBe(1)
            ->and($this->console->err)->toContain('--to');
    });

    it('leaves the old file alone when a key is missing', function () {
        file_put_contents($this->file, "OLD=1\n");

        expect(($this->export)())->toBe(1)
            ->and($this->console->err)->toContain('B')->toContain('[production-us]')
            ->and(file_get_contents($this->file))->toBe("OLD=1\n");
    });

    it('leaves the old file alone when an environment is locked or a value cannot be written', function () {
        file_put_contents($this->file, "OLD=1\n");
        ($this->store)('production-us')->set('B', "\xff");

        expect(($this->export)())->toBe(1)
            ->and($this->console->err)->toContain('[B]');

        ($this->store)('production')->locked = true;

        expect(($this->export)())->toBe(1)
            ->and(file_get_contents($this->file))->toBe("OLD=1\n")
            ->and(glob($this->directory.'/.keep-*'))->toBe([]);
    });

    it('refuses an environment that is only shared', function () {
        ($this->store)('production')->set('B', '1');

        expect($this->console->run("export --env=production --to={$this->file}"))->toBe(1)
            ->and($this->console->err)->toContain('deployable')
            ->and(is_file($this->file))->toBeFalse();
    });

    it('replaces a link instead of writing through it', function () {
        ($this->store)('production-us')->set('B', '1');
        file_put_contents($this->directory.'/shared.env', "OLD=1\n");
        symlink($this->directory.'/shared.env', $this->file);

        expect(($this->export)())->toBe(0)
            ->and(is_link($this->file))->toBeFalse()
            ->and(file_get_contents($this->directory.'/shared.env'))->toBe("OLD=1\n");
    });

    it('writes keys that keep.json does not list, and says so', function () {
        ($this->store)('production-us')->set('B', '1');
        ($this->store)('production-us')->set('STRAY', '1');

        expect(($this->export)())->toBe(0)
            ->and($this->console->err)->toContain('STRAY')
            ->and(file_get_contents($this->file))->toContain('STRAY=1');
    });

    it('stops when an environment variable would win over the file', function (string $options) {
        ($this->store)('production-us')->set('B', 'hunter2');
        file_put_contents($this->file, "OLD=1\n");
        setVariable('B', 'from-the-server');

        try {
            expect(($this->export)($options))->toBe(1)
                ->and($this->console->err)->toContain('B')->toContain('Laravel')->not->toContain('hunter2')->not->toContain('from-the-server')
                ->and(file_get_contents($this->file))->toBe("OLD=1\n");

            setVariable('B', 'hunter2');
            expect(($this->export)($options))->toBe(0);
        } finally {
            setVariable('B', null);
        }
    })->with(['', '--merge']);

    it('only warns about AWS variables, because the login may need them', function () {
        ($this->store)('production-us')->set('B', '1');
        ($this->store)('production-us')->set('AWS_ACCESS_KEY_ID', 'for-the-app');
        $before = getenv('AWS_ACCESS_KEY_ID');
        setVariable('AWS_ACCESS_KEY_ID', 'for-keep');

        try {
            expect(($this->export)())->toBe(0)
                ->and($this->console->err)->toContain('AWS_ACCESS_KEY_ID')->toContain('config:cache')->not->toContain('for-the-app')
                ->and(file_get_contents($this->file))->toContain('AWS_ACCESS_KEY_ID=for-the-app');
        } finally {
            setVariable('AWS_ACCESS_KEY_ID', $before === false ? null : $before);
        }
    });

    it('stops for an AWS variable that no login needs', function (string $name) {
        ($this->store)('production-us')->set('B', '1');
        ($this->store)('production-us')->set($name, 'for-the-app');
        $before = getenv($name);
        setVariable($name, 'from-the-server');

        try {
            expect(($this->export)())->toBe(1)
                ->and($this->console->err)->toContain("unset {$name}")
                ->and(file_exists($this->file))->toBeFalse();
        } finally {
            setVariable($name, $before === false ? null : $before);
        }
    })->with(['AWS_BUCKET', 'AWS_DEFAULT_REGION']);

    it('names a key that someone stored without Keep and that no app can read', function (string $key, string $options) {
        ($this->store)('production-us')->set('B', '1');
        ($this->store)('production')->set($key, 'hunter2');

        expect(($this->export)($options))->toBe(1)
            ->and($this->console->err)->toContain("[{$key}]", '[production]')->not->toContain('hunter2')
            ->and(file_exists($this->file))->toBeFalse();
    })->with(['A-B', '123'])->with(['', '--merge']);

    it('merges into a file without changing its lines', function () {
        file_put_contents($this->file, "# mine\nA=own\n");
        ($this->store)('production-us')->set('B', 'new');

        expect(($this->export)('--merge'))->toBe(0)
            ->and(file_get_contents($this->file))->toBe("# mine\nA=own\nB=new\n")
            ->and($this->console->err)->toContain('A')->toContain('--take')->not->toContain('shared')
            ->and(($this->export)('--merge --take=A'))->toBe(0)
            ->and(file_get_contents($this->file))->toBe("# mine\nA=shared\nB=new\n");
    });

    it('counts a line already in the file as present when merging', function () {
        file_put_contents($this->file, "B=own\n");

        expect(($this->export)('--merge'))->toBe(0)
            ->and(file_get_contents($this->file))->toBe("B=own\nA=shared\n");
    });

    it('refuses --take without --merge, or for a key with no value', function () {
        ($this->store)('production-us')->set('B', '1');

        expect(($this->export)('--take=A'))->toBe(1)
            ->and($this->console->err)->toContain('--merge')
            ->and(($this->export)('--merge --take=NOPE'))->toBe(1)
            ->and($this->console->err)->toContain('NOPE');
    });

    it('asks a person before dropping keys only their file has', function () {
        ($this->store)('production-us')->set('B', '1');
        file_put_contents($this->file, "MINE=1\n");

        expect(($this->export)('', keys: ["\n"]))->toBe(1)
            ->and(file_get_contents($this->file))->toBe("MINE=1\n")
            ->and(($this->export)('--yes', keys: []))->toBe(0)
            ->and(file_get_contents($this->file))->not->toContain('MINE');
    });
});

describe('run', function () {
    beforeEach(fn () => ($this->store)('production-us')->set('B', "b \$x\n'"));

    it('gives the program the values', function () {
        expect($this->console->run('run --env=production-us -- "'.PHP_BINARY."\" -r 'echo getenv(\"A\").getenv(\"B\");'"))->toBe(0)
            ->and($this->console->out)->toBe("sharedb \$x\n'");
    });

    it('tells the program which environment it is in, so Keep uses the same one there', function () {
        expect($this->console->run('run --env=production-us -- "'.PHP_BINARY."\" -r 'echo getenv(\"KEEP_ENV\");'"))->toBe(0)
            ->and($this->console->out)->toBe('production-us');
    });

    it('passes on input, errors, arguments and the exit code', function () {
        $code = 'fwrite(STDERR, "oops"); echo stream_get_contents(STDIN), " ", implode(" ", array_slice($argv, 1)); exit(7);';

        expect($this->console->run('run --env=production-us -- "'.PHP_BINARY."\" -r '{$code}' -- --env=x -v <b>", stdin: 'typed'))->toBe(7)
            ->and($this->console->out)->toBe('typed --env=x -v <b>')
            ->and($this->console->err)->toContain('oops');
    });

    it('does not start the program when a key is missing', function () {
        expect($this->console->run('run --env=staging -- touch '.$this->directory.'/ran'))->toBe(1)
            ->and($this->console->err)->toContain('A, B')
            ->and(is_file($this->directory.'/ran'))->toBeFalse();
    });

    it('refuses what it could only pass on incompletely', function (string $key, string $value) {
        ($this->store)('production-us')->set($key, $value);

        expect($this->console->run('run --env=production-us -- touch '.$this->directory.'/ran'))->toBe(1)
            ->and($this->console->err)->toContain($key)->not->toContain('hunter2')
            ->and(is_file($this->directory.'/ran'))->toBeFalse();
    })->with([
        'a name PHP uses itself' => ['ARGV', 'hunter2'],
        'a value that would be cut off' => ['CUT', "hunter2\0rest"],
    ]);

    it('fails when the program does not exist', function () {
        expect($this->console->run('run --env=production-us -- keep-no-such-program'))->toBeGreaterThan(0);
    });
});

describe('import', function () {
    beforeEach(function () {
        file_put_contents($this->directory.'/old.env', "A=shared\nB=hunter2\nC=\"two words\"\nEMPTY=\nDOTTED.NAME=x\n");
        $this->import = fn (string $options = '', ?array $keys = null) => $this->console->run("import {$this->directory}/old.env {$options}", keys: $keys);
    });

    it('sets values and lists their names', function () {
        expect(($this->import)('--env=local'))->toBe(0)
            ->and(($this->store)('local')->read())->toBe(['A' => 'shared', 'B' => 'hunter2', 'C' => 'two words'])
            ->and(array_keys($this->console->project()->keys()))->toBe(['A', 'B', 'C', 'EMPTY'])
            ->and($this->console->out.$this->console->err)->toContain('EMPTY')->toContain('DOTTED.NAME')->not->toContain('hunter2');
    });

    it('checks every value before it stores one', function () {
        file_put_contents($this->directory.'/old.env', "A=fine\nB=\"\xff\"\n");
        $before = file_get_contents($this->directory.'/keep.json');

        expect(($this->import)('--env=local'))->toBe(1)
            ->and($this->console->err)->toContain('[B]')
            ->and(($this->store)('local')->names())->toBe([])
            ->and(file_get_contents($this->directory.'/keep.json'))->toBe($before);
    });

    it('says what it stored when the store fails halfway', function () {
        ($this->store)('local')->failAfter = 1;

        expect(($this->import)('--env=local'))->toBe(1)
            ->and($this->console->err)->toContain('Stored before that: A.')->toContain('Not stored: B, C.')->toContain('again')
            ->and(($this->store)('local')->names())->toBe(['A'])
            ->and(array_keys($this->console->project()->keys()))->toBe(['A', 'B', 'C', 'EMPTY']);
    });

    it('leaves out what the parent already has', function () {
        expect(($this->import)('--env=production-us --yes'))->toBe(0)
            ->and(($this->store)('production-us')->names())->toBe(['B', 'C']);
    });

    it('keeps existing values unless told to overwrite', function () {
        ($this->store)('local')->set('B', 'current');

        expect(($this->import)('--env=local'))->toBe(0)
            ->and(($this->store)('local')->read()['B'])->toBe('current')
            ->and($this->console->err)->toContain('--overwrite')
            ->and(($this->import)('--env=local --overwrite'))->toBe(0)
            ->and(($this->store)('local')->read()['B'])->toBe('hunter2')
            ->and(($this->store)('local')->history('A'))->toHaveCount(1);
    });

    it('keeps a value that someone saves while it is running', function () {
        $store = ($this->store)('local');
        $uses = 0;
        $store->onUse = function () use ($store, &$uses) {
            if (++$uses === 2) {
                $store->onUse = null;
                $store->set('B', 'theirs');
            }
        };

        expect(($this->import)('--env=local'))->toBe(0)
            ->and($store->read())->toBe(['A' => 'shared', 'B' => 'theirs', 'C' => 'two words'])
            ->and($this->console->err)->toContain('another value is set (use --overwrite): B.');
    });

    it('sets blanks only on request', function () {
        expect(($this->import)('--env=local --keep-blank'))->toBe(0)
            ->and(($this->store)('local')->read()['EMPTY'])->toBe('');
    });

    it('never blanks an existing value without --overwrite', function () {
        ($this->store)('local')->set('EMPTY', 'current');

        expect(($this->import)('--env=local --keep-blank'))->toBe(0)
            ->and(($this->store)('local')->read()['EMPTY'])->toBe('current')
            ->and(($this->import)('--env=local --keep-blank --overwrite'))->toBe(0)
            ->and(($this->store)('local')->read()['EMPTY'])->toBe('');
    });

    it('asks a person which blanks to keep', function () {
        expect(($this->import)('--env=local', keys: [' ', "\n"]))->toBe(0)
            ->and(($this->store)('local')->read()['EMPTY'])->toBe('')
            ->and(($this->import)('--env=staging', keys: ["\n"]))->toBe(0)
            ->and(($this->store)('staging')->names())->not->toContain('EMPTY');
    });

    it('changes nothing in a dry run', function () {
        $before = file_get_contents($this->directory.'/keep.json');

        expect(($this->import)('--env=production-us --dry-run'))->toBe(0)
            ->and($this->console->err)->toContain('B, C')
            ->and(($this->store)('production-us')->names())->toBe([])
            ->and(file_get_contents($this->directory.'/keep.json'))->toBe($before);
    });

    it('guards a protected environment and says when the file is not there', function () {
        expect(($this->import)('--env=production-us'))->toBe(1)
            ->and(($this->store)('production-us')->names())->toBe([])
            ->and($this->console->run('import nowhere.env --env=local'))->toBe(1)
            ->and($this->console->err)->toContain('nowhere.env');
    });
});
