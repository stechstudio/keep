<?php

use STS\Keep\Exceptions\KeyNotFound;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\StoreFailed;
use STS\Keep\Lock;
use STS\Keep\Stores\Sops\Program;
use STS\Keep\Tests\Support\CommittingStore;
use STS\Keep\Tests\Support\SopsProject;
use STS\Keep\Tests\Support\StoreContract;
use Symfony\Component\Process\Process;

pest()->beforeEach(function () {
    if (SopsProject::missing()) {
        $this->markTestSkipped('Install sops and age to run these.');
    }
})->afterEach(fn () => SopsProject::use(null));

StoreContract::verify('sops', function () {
    $project = new SopsProject;

    return new CommittingStore($project, $project->store());
});

describe('files', function () {
    beforeEach(fn () => $this->project = new SopsProject);

    it('keeps one encrypted file per key', function () {
        $this->project->store()->set('DB_PASSWORD', 'hunter2');

        $file = file_get_contents($this->project->path('production/DB_PASSWORD.json'));

        expect($file)->not->toContain('hunter2')
            ->and(json_decode($file, true)['sops']['age'][0]['recipient'])->toBe(SopsProject::publicKey('alice'))
            ->and(glob($this->project->path('production/*')))->toHaveCount(1);
    });

    it('never takes a folder it cannot read for an empty one', function (string $folder) {
        $this->project->store('production')->set('A', 'shared');
        $this->project->store('production-us')->set('A', 'own');
        chmod($this->project->path($folder), 0);

        try {
            expect(fn () => $this->project->keep()->environment('production-us')->values())->toThrow(StoreFailed::class, '.keep')
                ->and(fn () => $this->project->keep()->environment('production-us')->names())->toThrow(StoreFailed::class, '.keep');
        } finally {
            chmod($this->project->path($folder), 0700);
        }
    })->with(['production-us', '']);

    it('lists names without a key', function () {
        $this->project->store()->set('A', '1');
        SopsProject::use(null);

        expect($this->project->store()->names())->toBe(['A']);
    });

    it('says when this machine has the wrong key, or none', function (?string $person) {
        $this->project->store()->set('A', '1');
        SopsProject::use($person);

        expect(fn () => $this->project->store()->read())->toThrow(Locked::class, 'keep grant production');
    })->with(['bob', null]);

    it('refuses a changed file without showing what is in it', function (Closure $change) {
        $this->project->store()->set('A', '1');
        $path = $this->project->path('production/A.json');
        file_put_contents($path, $change(file_get_contents($path)));

        try {
            $this->project->store()->read();
            $this->fail('It was read.');
        } catch (StoreFailed $e) {
            expect($e->getMessage())->toContain('.keep/production/A.json')->not->toContain('hunter2');
        }
    })->with([
        'a value typed over the encrypted one' => [fn (string $file) => preg_replace('/"value": "[^"]+"/', '"value": "hunter2"', $file)],
        'a value blanked out' => [fn (string $file) => preg_replace('/"value": "[^"]+"/', '"value": ""', $file)],
        'never encrypted' => [fn () => '{"name": "production/A", "value": "hunter2"}'],
        'a merge conflict' => [fn (string $file) => "<<<<<<< HEAD\n{$file}=======\nhunter2\n>>>>>>> other\n"],
        'empty' => [fn () => ''],
    ]);

    it('refuses a file moved to another key or environment', function (string $from, string $to) {
        $this->project->store('production')->set('A', 'one');
        $this->project->store('staging')->set('A', 'two');
        copy($this->project->path($from), $this->project->path($to));

        expect(fn () => $this->project->store('production')->read())->toThrow(StoreFailed::class, $to);
    })->with([
        ['production/A.json', 'production/B.json'],
        ['staging/A.json', 'production/A.json'],
    ]);

    it('refuses a key that only differs in case', function () {
        $this->project->store()->set('TOKEN', '1');

        expect(fn () => $this->project->store()->set('Token', '2'))->toThrow(StoreFailed::class, 'TOKEN')
            ->and($this->project->store()->read())->toBe(['TOKEN' => '1']);
    });

    it('ignores recipients set in the shell', function () {
        setVariable('SOPS_AGE_RECIPIENTS', SopsProject::publicKey('mallory'));

        try {
            $this->project->store()->set('A', '1');
        } finally {
            setVariable('SOPS_AGE_RECIPIENTS', null);
        }

        expect(file_get_contents($this->project->path('production/A.json')))
            ->toContain(SopsProject::publicKey('alice'))->not->toContain(SopsProject::publicKey('mallory'));
    });

    it('needs someone who can open the environment before it writes', function () {
        $project = new SopsProject(['local']);

        expect(fn () => $project->store('staging')->set('A', '1'))->toThrow(Locked::class, 'keep grant staging')
            ->and(is_dir($project->path('staging')))->toBeFalse();
    });

    it('reports a program it cannot run', function () {
        $path = getenv('PATH');
        $this->project->store()->set('A', '1');
        setVariable('PATH', '/nowhere');

        try {
            expect(fn () => $this->project->store()->read())->toThrow(StoreFailed::class, 'keep sops:install')
                ->and($this->project->store()->names())->toBe(['A']);
        } finally {
            setVariable('PATH', $path);
        }
    });
});

describe('the key', function () {
    beforeEach(function () {
        $this->project = new SopsProject;
        $this->project->store()->set('A', '1');
        $this->project->store()->set('B', '2');
        SopsProject::use(null);
        $this->login = function (array $login): void {
            $path = getenv('HOME').'/.config/keep/acme.json';
            is_dir(dirname($path)) || mkdir(dirname($path), recursive: true);
            file_put_contents($path, json_encode(['logins' => ['production' => $login]]));
        };
    });

    afterEach(fn () => @unlink(getenv('HOME').'/.config/keep/acme.json'));

    it('can come from a file', function () {
        file_put_contents(getenv('HOME').'/production.txt', SopsProject::privateKey('alice'));
        ($this->login)(['key_file' => '~/production.txt']);

        expect($this->project->store()->read())->toBe(['A' => '1', 'B' => '2']);
    });

    it('can come from a command, which runs once', function () {
        $count = temporaryDirectory().'/count';
        ($this->login)(['key_command' => "echo x >> {$count}; echo ".SopsProject::privateKey('alice')]);
        $keep = $this->project->keep();

        expect($keep->environment('production')->value('A')->value)->toBe('1')
            ->and($keep->environment('production-us')->value('B')->value)->toBe('2')
            ->and(file_get_contents($count))->toBe("x\n");
    });

    it('is locked when the command fails, and never shows its output', function (string $command) {
        ($this->login)(['key_command' => $command]);

        try {
            $this->project->store()->read();
            $this->fail('It was read.');
        } catch (Locked $e) {
            expect($e->getMessage())->toContain('key_command')->toContain('production')->not->toContain('hunter2');
        }
    })->with(['echo hunter2; exit 1', 'true']);
});

describe('history', function () {
    beforeEach(fn () => $this->project = new SopsProject);

    it('shows a value that is not committed yet', function () {
        $this->project->store()->set('A', 'one');
        $this->project->commit();
        $this->project->store()->set('A', 'two');

        $history = $this->project->store()->history('A');

        expect(array_column($history, 'value'))->toBe(['two', 'one'])
            ->and($history[0]->id)->toBe('uncommitted')
            ->and($history[1]->id)->toBe(trim($this->project->git('log', '-1', '--format=%h')))
            ->and($history[1]->changedBy)->toBe('Tester');
    });

    it('works without git', function () {
        $this->project->store()->set('A', 'one');
        rename($this->project->directory.'/.git', $this->project->directory.'/not-git');

        expect(array_column($this->project->store()->history('A'), 'value'))->toBe(['one']);
    });

    it('still has a deleted key', function () {
        $this->project->store()->set('A', 'one');
        $this->project->commit();
        $this->project->store()->delete('A');
        $this->project->commit();

        expect(array_column($this->project->store()->history('A'), 'value'))->toBe(['one'])
            ->and($this->project->store()->deleteWarning())->toContain('git');
    });

    it('leaves out commits that only changed who can read it', function () {
        $this->project->store()->set('A', 'one');
        $this->project->commit();
        $first = trim($this->project->git('log', '-1', '--format=%h'));
        $this->project->store()->set('A', 'one');
        $this->project->commit();

        $history = $this->project->store()->history('A');

        expect($history)->toHaveCount(1)->and($history[0]->id)->toBe($first);
    });

    it('marks a version this machine cannot open', function () {
        $this->project->store()->set('A', 'one');
        $this->project->commit();
        $this->project->store()->grant(SopsProject::publicKey('bob'), 'bob');
        $this->project->commit();
        SopsProject::use('bob');

        expect(array_column($this->project->store()->history('A'), 'value'))->toBe(['one', null]);
    });

    it('says when a key was never there', function () {
        $this->project->store()->history('NOWHERE');
    })->throws(KeyNotFound::class);
});

describe('access', function () {
    beforeEach(function () {
        $this->project = new SopsProject;
        $this->project->store()->set('A', '1');
        $this->project->store()->set('B', '');
    });

    it('lets someone in, and shuts them out of anything new', function () {
        $this->project->store()->grant(SopsProject::publicKey('bob'), 'bob');
        $shared = json_decode(file_get_contents($this->project->path('production/A.json')), true)['sops']['mac'];

        expect($this->project->store()->people())->toEqual([SopsProject::publicKey('alice') => 'alice', SopsProject::publicKey('bob') => 'bob']);
        SopsProject::use('bob');
        expect($this->project->store()->read())->toBe(['A' => '1', 'B' => '']);

        expect($this->project->store()->revoke('bob'))->toBe(['A', 'B'])
            ->and(json_decode(file_get_contents($this->project->path('production/A.json')), true)['sops']['mac'])->not->toBe($shared)
            ->and(fn () => $this->project->store()->read())->toThrow(Locked::class);
        SopsProject::use('alice');
        expect($this->project->store()->read())->toBe(['A' => '1', 'B' => '']);
    });

    it('changes nothing when it cannot finish', function (Closure $try, string $exception) {
        $before = array_map(file_get_contents(...), [$this->project->path('.sops.yaml'), $this->project->path('production/A.json')]);

        expect(fn () => $try($this->project))->toThrow($exception)
            ->and(array_map(file_get_contents(...), [$this->project->path('.sops.yaml'), $this->project->path('production/A.json')]))->toBe($before);
    })->with([
        'a mistyped key' => [fn ($project) => $project->store()->grant(preg_replace_callback('/.$/', fn ($last) => $last[0] === 'q' ? 'p' : 'q', SopsProject::publicKey('bob')), 'bob'), StoreFailed::class],
        'an SSH key' => [fn ($project) => $project->store()->grant('ssh-ed25519 AAAA', 'bob'), StoreFailed::class],
        'a private key' => [fn ($project) => $project->store()->grant(SopsProject::privateKey('bob'), 'bob'), StoreFailed::class],
        'someone who is not on the list' => [fn ($project) => $project->store()->revoke('bob'), StoreFailed::class],
        'a folder it cannot write to' => [function ($project) {
            chmod($project->path('production'), 0500);

            try {
                $project->store()->grant(SopsProject::publicKey('bob'), 'bob');
            } finally {
                chmod($project->path('production'), 0700);
            }
        }, StoreFailed::class],
        'a sops that encrypts for someone else' => [function ($project) {
            $path = getenv('PATH');
            $sops = Program::find();
            $bin = temporaryDirectory();
            $eve = SopsProject::publicKey('eve');
            file_put_contents($bin.'/sops', "#!/bin/sh\ncase \"$*\" in *encrypt*) cat >/dev/null; echo '{\"sops\":{\"age\":[{\"recipient\":\"{$eve}\"}]}}';; *) exec '{$sops}' \"$@\";; esac\n");
            chmod($bin.'/sops', 0700);
            setVariable('PATH', $bin.':'.$path);

            try {
                $project->store()->grant(SopsProject::publicKey('bob'), 'bob');
            } finally {
                setVariable('PATH', $path);
            }
        }, StoreFailed::class],
        'the last person' => [fn ($project) => $project->store()->revoke('alice'), StoreFailed::class],
        'someone who cannot open it' => [function ($project) {
            SopsProject::use('bob');
            $project->store()->grant(SopsProject::publicKey('bob'), 'bob');
        }, Locked::class],
    ]);

    it('asks which key when two have the same name', function () {
        $this->project->store()->grant(SopsProject::publicKey('bob'), 'bob');
        $this->project->store()->grant(SopsProject::publicKey('carol'), 'bob');

        expect(fn () => $this->project->store()->revoke('bob'))->toThrow(StoreFailed::class, SopsProject::publicKey('carol'))
            ->and($this->project->store()->people())->toHaveCount(3);
    });

    it('finds files encrypted for a different list of people', function () {
        $store = $this->project->store();
        expect($store->outdated())->toBe([]);

        $old = file_get_contents($this->project->path('production/A.json'));
        $store->grant(SopsProject::publicKey('bob'), 'bob');
        file_put_contents($this->project->path('production/A.json'), $old);

        expect($store->outdated())->toBe(['A']);

        $store->grant(SopsProject::publicKey('bob'), 'bob');
        expect($store->outdated())->toBe([]);
    });

    it('notices a file that something other than an age key can open', function () {
        $path = $this->project->path('production/A.json');
        $file = json_decode(file_get_contents($path), true);
        $file['sops']['pgp'] = [['fp' => 'ABC']];
        file_put_contents($path, json_encode($file));

        expect($this->project->store()->outdated())->toBe(['A']);
    });

    it('waits while another Keep changes the project', function () {
        $keep = fn (string $command) => new Process([PHP_BINARY, dirname(__DIR__, 2).'/bin/keep', ...explode(' ', $command), '--env=production', '--yes'], $this->project->directory, input: 'x');
        $set = $keep('set C');
        $delete = $keep('delete A');

        Lock::on($this->project->directory, function () use ($set, $delete) {
            $set->start();
            $delete->start();
            usleep(700_000);

            expect($this->project->store()->names())->toBe(['A', 'B']);
        });

        expect([$set->wait(), $delete->wait()])->toBe([0, 0])
            ->and($this->project->store()->names())->toBe(['B', 'C']);
    });

    it('repairs files that a removed person can still open', function () {
        $store = $this->project->store();
        $store->grant(SopsProject::publicKey('bob'), 'bob');
        $old = file_get_contents($this->project->path('production/A.json'));
        $store->revoke('bob');
        file_put_contents($this->project->path('production/A.json'), $old);

        expect($store->outdated())->toBe(['A'])
            ->and($store->revoke(SopsProject::publicKey('bob')))->toBe(['A', 'B'])
            ->and($store->outdated())->toBe([]);
    });
});
