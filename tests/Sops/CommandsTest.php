<?php

use STS\Keep\Exceptions\StoreFailed;
use STS\Keep\Stores\ProjectStoreFactory;
use STS\Keep\Stores\Sops\Installer;
use STS\Keep\Stores\Sops\Recipients;
use STS\Keep\Tests\Support\Console;
use STS\Keep\Tests\Support\SopsProject;

pest()->beforeEach(function () {
    if (SopsProject::missing()) {
        $this->markTestSkipped('Install sops and age to run these.');
    }
})->afterEach(fn () => SopsProject::use(null));

describe('grant and revoke', function () {
    beforeEach(function () {
        $this->project = new SopsProject;
        $this->console = new Console($this->project->directory, new ProjectStoreFactory);
        $this->bob = SopsProject::publicKey('bob');
        $this->console->run('set TOKEN --env=production --yes', stdin: 'one');
    });

    it('lets someone in', function () {
        expect($this->console->run("grant staging {$this->bob} --name=bob"))->toBe(0)
            ->and($this->console->err)->toContain('bob can now open [staging]')->toContain('.keep/')->not->toContain('also')
            ->and($this->project->store('staging')->people())->toHaveKey($this->bob);
    });

    it('asks before it changes a protected environment', function () {
        expect($this->console->run("grant production {$this->bob}"))->toBe(1)
            ->and($this->console->err)->toContain('--yes')
            ->and($this->console->run("grant production {$this->bob} --yes"))->toBe(0)
            ->and($this->console->run("revoke production {$this->bob}"))->toBe(1)
            ->and($this->console->err)->toContain('--yes');
    });

    it('points out a parent they still cannot open', function () {
        expect($this->console->run("grant production-us {$this->bob} --name=bob --yes"))->toBe(0)
            ->and($this->console->err)->toContain("grant production {$this->bob}");
    });

    it('lists every value to change, and where they still have access', function () {
        $this->console->run("grant production {$this->bob} --name=bob --yes");
        $this->console->run("grant staging {$this->bob}");

        expect($this->console->run('revoke production bob --yes'))->toBe(0)
            ->and($this->console->out)->toBe("TOKEN\n")
            ->and($this->console->err)->toContain('earlier commits')->toContain('still open [staging]');
    });

    it('is only for SOPS', function () {
        $console = new Console(projectDirectory());

        expect($console->run("grant local {$this->bob}"))->toBe(1)
            ->and($console->err)->toContain('access:template')
            ->and($console->run('revoke local bob'))->toBe(1)
            ->and($this->console->run('access:template'))->toBe(1)
            ->and($this->console->err)->toContain('keep grant');
    });
});

describe('doctor', function () {
    beforeEach(function () {
        $this->project = new SopsProject;
        $this->console = new Console($this->project->directory, new ProjectStoreFactory);
        $this->console->run('set TOKEN --env=staging', stdin: 'one');
    });

    it('shows who can open each environment', function () {
        expect($this->console->run('doctor'))->toBe(0)
            ->and($this->console->out)->toContain('alice')
            ->and($this->console->run('doctor --env=staging --json'))->toBe(0)
            ->and(json_decode($this->console->out, true))->toBe(['staging' => [
                'access' => 'open',
                'people' => [SopsProject::publicKey('alice') => 'alice'],
            ]]);
    });

    it('knows who can open an environment that has no values yet', function () {
        SopsProject::use('bob');

        expect($this->console->run('doctor --env=local --json'))->toBe(1)
            ->and(json_decode($this->console->out, true)['local']['access'])->toBe('locked')
            ->and($this->console->err)->not->toContain('.keep/local/');
    });

    it('says when nobody can open an environment', function () {
        $project = new SopsProject(['local']);
        $console = new Console($project->directory, new ProjectStoreFactory);

        expect($console->run('doctor --env=staging'))->toBe(1)
            ->and($console->err)->toContain('grant staging');
    });

    it('finds files a merge left behind, and says how to repair them', function () {
        $old = file_get_contents($this->project->path('staging/TOKEN.json'));
        $this->console->run('grant staging '.SopsProject::publicKey('bob'));
        file_put_contents($this->project->path('staging/TOKEN.json'), $old);

        expect($this->console->run('doctor --env=staging'))->toBe(1)
            ->and($this->console->err)->toContain('TOKEN');

        preg_match('/vendor\/bin\/keep (grant staging \S+)/', $this->console->err, $repair);

        expect($this->console->run($repair[1]))->toBe(0)
            ->and($this->console->run('doctor --env=staging'))->toBe(0);
    });
});

describe('check', function () {
    it('fails for files that other people than the list shows can open, in a parent too', function () {
        $project = new SopsProject;
        $console = new Console($project->directory, new ProjectStoreFactory);
        $console->run('set TOKEN --env=production --yes', stdin: 'one');
        $old = file_get_contents($project->path('production/TOKEN.json'));
        $project->store('production')->grant(SopsProject::publicKey('bob'), 'bob');

        // Checking needs no key, so it can run anywhere.
        SopsProject::use(null);
        $console->run('set TOKEN --env=staging', stdin: 'one');
        $console->run('set TOKEN --env=local', stdin: 'one');
        expect($console->run('check'))->toBe(0);

        file_put_contents($project->path('production/TOKEN.json'), $old);

        expect($console->run('check --env=production-us'))->toBe(1)
            ->and($console->err)->toContain('[production]')->toContain('TOKEN')->toContain('keep grant production')
            ->and($console->run('check'))->toBe(1)
            ->and(substr_count($console->err, 'keep grant production'))->toBe(1);
    });
});

describe('earlier values', function () {
    beforeEach(function () {
        $this->project = new SopsProject;
        $this->console = new Console($this->project->directory, new ProjectStoreFactory);
        $this->console->run('set TOKEN --env=staging', stdin: 'one');
        $this->project->commit();
    });

    it('can bring back a deleted value', function () {
        expect($this->console->run('delete TOKEN --env=staging'))->toBe(0)
            ->and($this->console->err)->toContain('git');

        $this->console->run('history TOKEN --env=staging --json');
        $latest = json_decode($this->console->out, true)[0];

        expect($latest['deleted'])->toBeTrue()
            ->and($this->console->run('history TOKEN --env=staging'))->toBe(0)
            ->and($this->console->err)->toContain('was deleted')
            ->and($this->console->run("restore TOKEN {$latest['version']} --env=staging"))->toBe(0)
            ->and($this->project->store('staging')->read())->toBe(['TOKEN' => 'one']);
    });

    it('shows a version this machine cannot open, and refuses to bring it back', function () {
        $this->console->run('grant staging '.SopsProject::publicKey('bob'));
        $this->project->commit();
        SopsProject::use('bob');

        expect($this->console->run('history TOKEN --env=staging --reveal'))->toBe(0)
            ->and($this->console->out)->toContain('one')->toContain("(can't open)");

        $this->console->run('history TOKEN --env=staging --reveal --json');
        $versions = json_decode($this->console->out, true);

        expect(array_column($versions, 'value'))->toBe(['one', null])
            ->and($this->console->run("restore TOKEN {$versions[1]['version']} --env=staging"))->toBe(1)
            ->and($this->console->err)->toContain($versions[1]['version']);
    });
});

describe('init', function () {
    beforeEach(function () {
        $this->directory = temporaryDirectory();
        $this->console = new Console($this->directory, new ProjectStoreFactory);
    });

    it('needs nothing from AWS, and lets you in', function () {
        expect($this->console->run('init --app=acme --store=sops --public-key='.SopsProject::publicKey('alice')))->toBe(0)
            ->and(json_decode(file_get_contents($this->directory.'/keep.json'), true))->not->toHaveKeys(['region', 'account'])
            ->and(array_keys(Recipients::load($this->directory)->for('production')))->toBe([SopsProject::publicKey('alice')])
            ->and($this->console->err)->toContain('review')->toContain('import')->not->toContain('AWS')->not->toContain('grant');
    });

    it('finds the key this machine already has', function () {
        setVariable('SOPS_AGE_KEY_FILE', $this->directory.'/keys.txt');
        file_put_contents($this->directory.'/keys.txt', '# public key: '.SopsProject::publicKey('alice')."\n".SopsProject::privateKey('alice'));

        try {
            expect($this->console->run('init --app=acme --store=sops'))->toBe(0)
                ->and(array_keys(Recipients::load($this->directory)->for('local')))->toBe([SopsProject::publicKey('alice')]);
        } finally {
            setVariable('SOPS_AGE_KEY_FILE', null);
        }
    });

    it('explains how to make a key when there is none', function () {
        expect($this->console->run('init --app=acme --store=sops --environments=local'))->toBe(0)
            ->and($this->console->err)->toContain('age-keygen -o')->toContain('grant local')
            ->and(is_file($this->directory.'/'.Recipients::FILE))->toBeFalse();
    });

    it('will not reuse a list of people it finds without a project', function () {
        $list = Recipients::load($this->directory)->with('production', SopsProject::publicKey('eve'), null);
        $list->save();

        expect($this->console->run('init --app=acme --store=sops --public-key='.SopsProject::publicKey('alice')))->toBe(1)
            ->and($this->console->err)->toContain(Recipients::FILE)
            ->and(is_file($this->directory.'/keep.json'))->toBeFalse()
            ->and(Recipients::load($this->directory)->for('production'))->toHaveCount(1);
    });

    it('changes nothing when the public key is wrong', function () {
        expect($this->console->run('init --app=acme --store=sops --public-key=ssh-ed25519'))->toBe(1)
            ->and(is_file($this->directory.'/keep.json'))->toBeFalse();
    });
});

describe('the installer', function () {
    beforeEach(function () {
        $this->source = temporaryDirectory();
        mkdir($this->source.'/v'.Installer::VERSION);
        $this->publish = fn (string $program) => file_put_contents($this->source.'/v'.Installer::VERSION.'/sops-v'.Installer::VERSION.'.'.Installer::platform(), $program);
        setVariable('XDG_DATA_HOME', temporaryDirectory());
    });

    afterEach(fn () => setVariable('XDG_DATA_HOME', null));

    it('installs a program that matches its checksum', function () {
        ($this->publish)("#!/bin/sh\necho hello\n");
        $installer = new Installer('file://'.$this->source, [Installer::platform() => hash('sha256', "#!/bin/sh\necho hello\n")]);

        expect(is_file(Installer::path()))->toBeFalse()
            ->and($installer->install())->toBe(Installer::path())
            ->and(shell_exec(escapeshellarg(Installer::path())))->toBe("hello\n");
    });

    it('installs nothing that does not', function () {
        ($this->publish)('something else');

        expect(fn () => (new Installer('file://'.$this->source))->install())->toThrow(StoreFailed::class, 'checksum')
            ->and(glob(dirname(Installer::path()).'/*'))->toBe([]);
    });

    it('says when it cannot download', function () {
        (new Installer('file:///nowhere'))->install();
    })->throws(StoreFailed::class, 'https://github.com/getsops/sops');
});
