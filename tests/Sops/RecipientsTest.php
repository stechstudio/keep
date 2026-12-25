<?php

use STS\Keep\Exceptions\InvalidProject;
use STS\Keep\Stores\Sops\Recipients;

beforeEach(function () {
    $this->directory = temporaryDirectory();
    $this->path = $this->directory.'/.keep/.sops.yaml';
});

it('writes rules that sops understands', function () {
    Recipients::load($this->directory)
        ->with('production', 'age1bbb', 'bob')
        ->with('production', 'age1aaa', null)
        ->with('local', 'age1bbb', null)
        ->save();

    expect(json_decode(file_get_contents($this->path), true))->toBe([
        'creation_rules' => [
            ['path_regex' => '^local/', 'age' => ['age1bbb']],
            ['path_regex' => '^production/', 'age' => ['age1aaa', 'age1bbb']],
        ],
        'people' => ['age1bbb' => 'bob'],
    ])->and(Recipients::load($this->directory)->for('production'))->toBe(['age1aaa' => null, 'age1bbb' => 'bob'])
        ->and(Recipients::load($this->directory)->for('staging'))->toBe([]);
});

it('forgets a name only when nobody uses it', function () {
    $recipients = Recipients::load($this->directory)
        ->with('production', 'age1bbb', 'bob')
        ->with('local', 'age1bbb', null);

    expect($recipients->without('production', 'age1bbb')->for('local'))->toBe(['age1bbb' => 'bob'])
        ->and($recipients->without('production', 'age1bbb')->without('local', 'age1bbb')->toArray())->toBe(['creation_rules' => [], 'people' => []]);
});

it('refuses rules that could send secrets to someone it does not show', function (mixed $data) {
    mkdir($this->directory.'/.keep');
    file_put_contents($this->path, is_string($data) ? $data : json_encode($data));

    Recipients::load($this->directory);
})->with([
    'not JSON' => ['creation_rules: []'],
    'a wider pattern' => [['creation_rules' => [['path_regex' => '.*', 'age' => ['age1x']]]]],
    'two rules for one environment' => [['creation_rules' => [['path_regex' => '^a/', 'age' => ['age1x']], ['path_regex' => '^a/', 'age' => ['age1y']]]]],
    'another kind of key' => [['creation_rules' => [['path_regex' => '^a/', 'age' => ['age1x'], 'pgp' => 'F00']]]],
    'a value left readable' => [['creation_rules' => [['path_regex' => '^a/', 'age' => ['age1x'], 'encrypted_regex' => 'name']]]],
    'something that is not a key' => [['creation_rules' => [['path_regex' => '^a/', 'age' => ['bob']]]]],
    'an unknown setting' => [['creation_rules' => [], 'stores' => []]],
])->throws(InvalidProject::class, '.sops.yaml');
