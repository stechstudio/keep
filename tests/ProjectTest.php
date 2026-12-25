<?php

use STS\Keep\Exceptions\InvalidProject;
use STS\Keep\KeyRule;
use STS\Keep\Project;
use Symfony\Component\Process\Process;

it('finds the project file from a folder inside the project', function () {
    $directory = projectDirectory();
    mkdir($directory.'/app/Models', recursive: true);

    $project = Project::find($directory.'/app/Models');

    expect($project->app)->toBe('acme')
        ->and($project->store)->toBe('aws-ssm')
        ->and($project->directory)->toBe($directory);
});

it('points to init when there is no project file', function () {
    Project::find(temporaryDirectory());
})->throws(InvalidProject::class, 'keep init');

it('rejects a file it cannot read as JSON', function () {
    $directory = temporaryDirectory();
    file_put_contents($directory.'/keep.json', '{"app": ');

    Project::find($directory);
})->throws(InvalidProject::class, 'not valid JSON');

it('names the problem in a bad project file', function (array $overrides, string $message) {
    expect(fn () => Project::find(projectDirectory($overrides)))->toThrow(InvalidProject::class, $message);
})->with([
    'app name' => [['app' => 'Acme App'], 'Acme App'],
    'reserved app name' => [['app' => 'aws-thing'], 'aws-thing'],
    'missing app name' => [['app' => null], 'app'],
    'store' => [['store' => 'floppy'], 'floppy'],
    'no environments' => [['environments' => []], 'environments'],
    'environments of the wrong type' => [['environments' => 'local'], 'environments'],
    'environment name' => [['environments' => ['Prod!' => []]], 'Prod!'],
    'environment of the wrong type' => [['environments' => ['local' => true]], 'local'],
    'setting of the wrong type' => [['environments' => ['production' => ['protected' => 'yes']]], 'protected'],
    'account written as a number' => [['account' => 123456789012], 'account'],
    'unknown parent' => [['environments' => ['us' => ['extends' => 'nowhere']]], 'nowhere'],
    'itself as parent' => [['environments' => ['us' => ['extends' => 'us']]], 'us'],
    'two levels of parents' => [['environments' => [
        'a' => [], 'b' => ['extends' => 'a'], 'c' => ['extends' => 'b'],
    ]], 'one level'],
    'no keys' => [['keys' => null], 'keys'],
    'keys of the wrong type' => [['keys' => 'A'], 'keys'],
    'key name' => [['keys' => ['BAD-KEY' => []]], 'BAD-KEY'],
    'unknown environment in only' => [['keys' => ['A' => ['only' => ['prod']]]], 'prod'],
]);

it('gives a child the settings of its parent unless it has its own', function () {
    $project = Project::find(projectDirectory());

    $us = $project->environment('production-us');
    $ca = $project->environment('production-ca');

    expect($us->parent)->toBe('production')
        ->and($us->protected)->toBeTrue()
        ->and($us->deployable)->toBeTrue()
        ->and($us->region)->toBe('us-east-1')
        ->and($us->account)->toBe('123456789012')
        ->and($ca->region)->toBe('ca-central-1')
        ->and($project->environment('production')->deployable)->toBeFalse()
        ->and($project->environment('local')->protected)->toBeFalse();
});

it('keeps a child protected when its parent is', function () {
    $project = Project::find(projectDirectory(['environments' => [
        'production' => ['protected' => true],
        'production-eu' => ['extends' => 'production', 'protected' => false],
    ]]));

    expect($project->environment('production-eu')->protected)->toBeTrue();
});

it('takes region and account from the parent before the project', function () {
    $project = Project::find(projectDirectory(['environments' => [
        'production' => ['region' => 'eu-west-1', 'account' => '999999999999'],
        'production-eu' => ['extends' => 'production'],
    ]]));

    expect($project->environment('production-eu')->region)->toBe('eu-west-1')
        ->and($project->environment('production-eu')->account)->toBe('999999999999');
});

it('lists the environments when asked for one that does not exist', function () {
    Project::find(projectDirectory())->environment('prod');
})->throws(InvalidProject::class, 'local, staging, production, production-us, production-ca');

it('knows where a key is required', function (array $rule, array $expected) {
    $project = Project::find(projectDirectory(['keys' => ['A' => (object) $rule]]));
    $key = $project->keys()['A'];

    $required = array_values(array_filter(
        array_keys($project->environments()),
        fn (string $name) => $key->requiredIn($project->environment($name)),
    ));

    expect($required)->toBe($expected);
})->with([
    'everywhere it can be deployed' => [[], ['local', 'staging', 'production-us', 'production-ca']],
    'only includes children' => [['only' => ['production']], ['production-us', 'production-ca']],
    'only one child' => [['only' => ['production-ca']], ['production-ca']],
    'optional' => [['optional' => true], []],
]);

it('saves a new key without disturbing the rest of the file', function () {
    $directory = projectDirectory(['notes' => 'https://example.com/a', 'keys' => ['ZED' => ['plain' => true, 'why' => 'x']]]);

    Project::find($directory)->addKeys(new KeyRule('ALPHA', only: ['staging']));

    $json = (string) file_get_contents($directory.'/keep.json');
    $data = json_decode($json, true);

    expect(array_keys($data))->toBe(['app', 'store', 'region', 'account', 'environments', 'keys', 'notes'])
        ->and($data['keys'])->toBe(['ALPHA' => ['only' => ['staging']], 'ZED' => ['plain' => true, 'why' => 'x']])
        ->and($json)->toContain('"local": {}')
        ->and($json)->toContain('https://example.com/a')
        ->and($json)->toEndWith("}\n");
});

it('writes a key without rules as an empty object', function () {
    $directory = projectDirectory();
    $project = Project::find($directory);
    $project->addKeys(new KeyRule('ALPHA'));

    expect(file_get_contents($directory.'/keep.json'))->toContain('"ALPHA": {}')
        ->and(Project::find($directory)->keys())->toHaveKey('ALPHA');

    $project->removeKey('ALPHA');

    expect(file_get_contents($directory.'/keep.json'))->toContain('"keys": {}')
        ->and(Project::find($directory)->keys())->toBe([]);
});

it('keeps what someone else changed in the meantime', function () {
    $directory = projectDirectory(['keys' => ['GONE' => (object) [], 'KEPT' => ['plain' => true, 'why' => 'x']]]);
    $mine = Project::find($directory);
    $theirs = Project::find($directory);

    $theirs->addKeys(new KeyRule('THEIRS', optional: true));
    $theirs->removeKey('GONE');
    $mine->addKeys(new KeyRule('MINE'), new KeyRule('THEIRS'), new KeyRule('KEPT'));

    expect(json_decode((string) file_get_contents($directory.'/keep.json'), true)['keys'])
        ->toBe(['KEPT' => ['plain' => true, 'why' => 'x'], 'MINE' => [], 'THEIRS' => ['optional' => true]])
        ->and(array_keys($mine->keys()))->toBe(['KEPT', 'MINE', 'THEIRS'])
        ->and($mine->keys()['THEIRS']->optional)->toBeTrue();
});

it('loses nothing when several processes add keys at once', function () {
    $directory = projectDirectory();
    $code = 'require $argv[1]; foreach (range(1, 10) as $i) { STS\Keep\Project::find($argv[2])->addKeys(new STS\Keep\KeyRule("KEY_{$argv[3]}_{$i}")); }';
    $processes = array_map(fn (int $i) => new Process([PHP_BINARY, '-r', $code, '--', dirname(__DIR__).'/vendor/autoload.php', $directory, (string) $i]), range(1, 6));

    array_map(fn (Process $process) => $process->start(), $processes);
    array_map(fn (Process $process) => $process->wait(), $processes);

    expect(array_map(fn (Process $process) => $process->getErrorOutput().$process->getOutput(), $processes))->toBe(array_fill(0, 6, ''))
        ->and(Project::find($directory)->keys())->toHaveCount(60)
        ->and(scandir($directory))->toBe(['.', '..', 'keep.json']);
});

it('changes the settings of a key and keeps your notes about it', function () {
    $directory = projectDirectory(['keys' => ['A' => ['plain' => true, 'only' => ['local'], 'why' => 'x']]]);

    Project::find($directory)->changeKey(new KeyRule('A', optional: true));

    expect(json_decode((string) file_get_contents($directory.'/keep.json'), true)['keys'])->toEqual(['A' => ['why' => 'x', 'optional' => true]]);
});

it('keeps the permissions of the project file and follows a link to it', function () {
    $directory = projectDirectory();
    chmod($directory.'/keep.json', 0664);
    rename($directory.'/keep.json', $directory.'/real.json');
    symlink($directory.'/real.json', $directory.'/keep.json');

    Project::find($directory)->addKeys(new KeyRule('A'));
    clearstatcache();

    expect(is_link($directory.'/keep.json'))->toBeTrue()
        ->and(file_get_contents($directory.'/real.json'))->toContain('"A": {}')
        ->and(fileperms($directory.'/real.json') & 0777)->toBe(0664);
});

it('creates a project file and refuses to replace one', function () {
    $directory = temporaryDirectory();

    expect(Project::create($directory, projectData())->app)->toBe('acme')
        ->and(Project::find($directory)->environment('production-us')->protected)->toBeTrue()
        ->and(fn () => Project::create($directory, projectData()))->toThrow(InvalidProject::class, 'already');
});

it('does not leave a file behind when the data is wrong', function () {
    $directory = temporaryDirectory();

    expect(fn () => Project::create($directory, projectData(['app' => '!'])))->toThrow(InvalidProject::class)
        ->and(is_file($directory.'/keep.json'))->toBeFalse();
});
