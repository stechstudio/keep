<?php

use Dotenv\Dotenv;
use STS\Keep\EnvFile;
use STS\Keep\Exceptions\UnwritableValue;

dataset('awkward values', [
    'multi-line key' => ["-----BEGIN KEY-----\nab+/c=\n-----END KEY-----\n"],
    'windows line endings' => ["one\r\ntwo"],
    'double quotes' => ['say "hi"'],
    'single quotes' => ["it's"],
    'dollar' => ['pa$word'],
    'reference' => ['${APP_NAME}'],
    'escaped reference' => ['\${APP_NAME}'],
    'hash' => ['abc #not a comment'],
    'leading hash' => ['#abc'],
    'spaces around' => ['  abc  '],
    'leading dash' => ['-abc'],
    'backslashes' => ['C:\new\table\\'],
    'backslash before quote' => ['a\"b'],
    'literal backslash n' => ['a\nb'],
    'tab' => ["a\tb"],
    'equals' => ['base64:abc=='],
    'unicode' => ['pässwörd 🔑'],
    'blank' => [''],
    'null' => ['null'],
    'json' => ['{"a": "b\/c", "d": [1]}'],
    'backtick and bang' => ['a`b!c'],
]);

it('writes values that read back exactly', function (string $value) {
    $content = EnvFile::render(['BEFORE' => 'x', 'VALUE' => $value, 'AFTER' => 'y']);

    expect(Dotenv::parse($content))->toBe(['BEFORE' => 'x', 'VALUE' => $value, 'AFTER' => 'y'])
        ->and(EnvFile::parse($content)['VALUE'])->toBe($value);
})->with('awkward values');

it('leaves simple values unquoted', function () {
    expect(EnvFile::render(['A' => 'https://acme.test:8080/x', 'B' => 'true', 'C' => '']))
        ->toBe("A=https://acme.test:8080/x\nB=true\nC=\n");
});

it('refuses a value it cannot write, by name only', function (string $value) {
    try {
        EnvFile::render(['GOOD' => 'x', 'BAD' => $value]);
    } catch (UnwritableValue $e) {
        expect($e->getMessage())->toContain('BAD')->not->toContain('topsecret');

        return;
    }

    $this->fail('Expected the value to be refused.');
})->with(['invalid unicode' => ["topsecret\xff"], 'null byte' => ["topsecret\0"]]);

it('says so when a file cannot be read as an env file, without quoting it', function () {
    try {
        EnvFile::parse('PASSWORD=top secret');
    } catch (UnwritableValue $e) {
        expect($e->getMessage())->not->toContain('secret');

        return;
    }

    $this->fail('Expected the file to be refused.');
});

it('writes a file only the owner can read', function () {
    $path = temporaryDirectory().'/.env';
    file_put_contents($path, 'OLD=1');
    chmod($path, 0644);

    EnvFile::write($path, "A=1\n");

    expect(file_get_contents($path))->toBe("A=1\n")
        ->and(fileperms($path) & 0777)->toBe(0600)
        ->and(scandir(dirname($path)))->toBe(['.', '..', '.env']);
});

it('replaces a link instead of writing through it', function () {
    $directory = temporaryDirectory();
    file_put_contents($directory.'/shared', 'SHARED=1');
    mkdir($directory.'/release');
    symlink($directory.'/shared', $directory.'/release/.env');

    EnvFile::write($directory.'/release/.env', "A=1\n");

    expect(is_link($directory.'/release/.env'))->toBeFalse()
        ->and(file_get_contents($directory.'/release/.env'))->toBe("A=1\n")
        ->and(file_get_contents($directory.'/shared'))->toBe('SHARED=1');
});

it('leaves everything alone when it cannot write', function () {
    $directory = temporaryDirectory();
    mkdir($directory.'/.env');

    expect(fn () => EnvFile::write($directory.'/.env', "A=1\n"))->toThrow(UnwritableValue::class)
        ->and(fn () => EnvFile::write($directory.'/missing/.env', "A=1\n"))->toThrow(UnwritableValue::class)
        ->and(scandir($directory))->toBe(['.', '..', '.env']);
});

it('adds missing lines and keeps the rest', function () {
    $existing = "# Mine\nAPP_URL=http://acme.test\n\nDB_PASSWORD='local'\n";

    $result = EnvFile::merge($existing, ['APP_URL' => 'http://shared.test', 'DB_PASSWORD' => 'local', 'STRIPE' => 'a b']);

    expect($result['content'])->toBe($existing."STRIPE=\"a b\"\n")
        ->and($result['added'])->toBe(['STRIPE'])
        ->and($result['differs'])->toBe(['APP_URL']);
});

it('takes the shared value when asked, even over several lines', function () {
    $existing = "A=1\nPEM=\"one\ntwo\"\nexport B=2 # note\nC=3";

    $result = EnvFile::merge($existing, ['PEM' => "x\ny", 'B' => '9', 'C' => '3'], take: ['PEM', 'B']);

    expect(EnvFile::parse($result['content']))->toBe(['A' => '1', 'PEM' => "x\ny", 'B' => '9', 'C' => '3'])
        ->and($result['content'])->toStartWith("A=1\n")
        ->and($result['differs'])->toBe([]);
});

it('keeps every line, whatever line endings the file has', function (string $end) {
    $result = EnvFile::merge("A=1{$end}B=\"one{$end}two\"{$end}C=3{$end}", ['A' => '9', 'D' => '4'], take: ['A']);

    expect(EnvFile::parse($result['content']))->toBe(['A' => '9', 'B' => "one\ntwo", 'C' => '3', 'D' => '4']);
})->with(['unix' => "\n", 'windows' => "\r\n", 'old mac' => "\r"]);

it('finds the right lines in an awkward file, or refuses', function (string $existing) {
    $expected = array_replace(EnvFile::parse($existing), ['A' => 'x"\\', 'NEW' => "a\nb"]);

    try {
        $content = EnvFile::merge($existing, ['A' => 'x"\\', 'NEW' => "a\nb"], take: ['A'])['content'];
    } catch (UnwritableValue) {
        $content = null;
    }

    expect($content === null ? $expected : EnvFile::parse($content))->toEqual($expected);
})->with([
    'a comment with an open quote' => ["# note=\"x\nA=1\nB=2\n"],
    'a note with an open quote' => ["B=2 # x=\"y\nA=1\n"],
    'escaped backslashes and quotes' => ["B=\"one\\\\\"\nA=\"1\\\"\n2\"\nC=3\n"],
    'the same key twice' => ["A=1\nB=2\nA=\"3\n4\"\n"],
    'spaces, export and quoted names' => [" export  A = 1\n\n\"B\"=2\n'C'=3"],
]);

it('adds a line break before new lines when the file lacks one', function () {
    expect(EnvFile::merge('A=1', ['B' => '2'])['content'])->toBe("A=1\nB=2\n");
});

it('refuses a change that an open quote in the file would swallow', function () {
    // Alone, the last line is a value. With a line after it, it would start one that never ends.
    $file = "OLD=1\nODD==\"#";

    expect(EnvFile::parse($file))->toHaveKey('ODD')
        ->and(fn () => EnvFile::merge($file, ['NEW' => 'hunter2']))->toThrow(UnwritableValue::class, 'NEW');
});
