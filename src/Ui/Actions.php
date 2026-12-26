<?php

declare(strict_types=1);

namespace STS\Keep\Ui;

use Closure;
use STS\Keep\Environment;
use STS\Keep\EnvironmentDefinition;
use STS\Keep\Exceptions\KeyNotFound;
use STS\Keep\Exceptions\Locked;
use STS\Keep\Exceptions\LoginExpired;
use STS\Keep\Keep;
use STS\Keep\KeyRule;
use STS\Keep\KeyState;
use STS\Keep\Overview;
use STS\Keep\Stores\Version;

/** What the page can ask for. Only reveal() returns a value. */
final readonly class Actions
{
    /** The ones that change something. */
    public const CHANGES = ['set', 'delete', 'restore', 'rule', 'forget'];

    /**
     * @param  string  $secret  signs the marks that show whether a value has changed
     * @param  Closure(string): void  $log  tells the person at the terminal what changed
     */
    public function __construct(private Keep $keep, private string $secret, private Closure $log) {}

    /** @return array<string, mixed> */
    public function run(string $action, Fields $fields): array
    {
        return match ($action) {
            'overview' => $this->overview(),
            'open' => $this->open($fields),
            'holders' => $this->holders($fields),
            'reveal' => $this->reveal($fields),
            'set' => $this->set($fields),
            'delete' => $this->delete($fields),
            'restore' => $this->restore($fields),
            'rule' => $this->rule($fields),
            'forget' => $this->forget($fields),
            default => throw new Refused(404, 'There is no such action.'),
        };
    }

    /** @return array<string, mixed> */
    private function overview(): array
    {
        $project = $this->keep->project();
        $overview = Overview::of($this->keep);

        return [
            'app' => $project->app,
            'store' => $project->store,
            'environments' => array_map(fn (EnvironmentDefinition $environment) => [
                'name' => $environment->name,
                'parent' => $environment->parent,
                'protected' => $environment->protected,
                'deployable' => $environment->deployable,
                'locked' => $overview->locked[$environment->name] ?? null,
            ], array_values($project->environments())),
            'keys' => array_map(function (string $name, array $states) use ($project) {
                $rule = $project->keys()[$name] ?? new KeyRule($name);

                return [
                    'name' => $name,
                    'listed' => isset($project->keys()[$name]),
                    'plain' => $rule->plain,
                    'optional' => $rule->optional,
                    'only' => $rule->only,
                    'states' => array_map(fn (KeyState $state) => $state->value, $states),
                ];
            }, array_keys($overview->states), $overview->states),
        ];
    }

    /** @return array<string, mixed> */
    private function open(Fields $fields): array
    {
        $key = $fields->text('key');
        $environment = $this->environment($fields);
        $history = $this->history($environment, $key);

        return [
            ...$this->standing($environment, $key, $history),
            'plain' => $this->plain($key),
            'held' => $this->held($history),
            'delete_warning' => $environment->deleteWarning(),
            'versions' => array_map(fn (Version $version) => [
                'id' => $version->id,
                'changed_at' => $version->changedAt?->format(DATE_ATOM),
                'changed_by' => $version->changedBy,
                'readable' => $version->value !== null,
                'mark' => $this->versionMark($environment, $key, $version),
            ], $history),
        ];
    }

    /**
     * What deleting a key everywhere would delete.
     *
     * @return array<string, mixed>
     */
    private function holders(Fields $fields): array
    {
        return ['was' => (object) $this->marks($fields->text('key'))];
    }

    /** @return array<string, mixed> */
    private function reveal(Fields $fields): array
    {
        $key = $fields->text('key');
        $environment = $this->environment($fields);
        $id = $fields->optionalText('version');

        $this->confirmProtected($environment, $fields);

        if ($id === null) {
            $value = $environment->value($key);

            return ['value' => $value->value, 'from' => $value->from];
        }

        foreach ($this->history($environment, $key) as $version) {
            if ($version->id === $id && $version->value !== null) {
                return ['value' => $version->value, 'from' => $environment->name()];
            }
        }

        throw new KeyNotFound("Keep can't open version [{$id}] of [{$key}] in [{$environment->name()}].");
    }

    /** @return array<string, mixed> */
    private function set(Fields $fields): array
    {
        $key = $fields->text('key');
        $value = $fields->text('value');
        $environment = $this->environment($fields);
        $rule = $fields->group('rule');

        if ($value === '' && ! $fields->flag('blank')) {
            throw new Refused(422, 'Type a value, or say that it should be blank.', 'blank');
        }

        $this->confirmProtected($environment, $fields);

        // Their settings would win, and could show the value this person means to hide.
        if ($rule !== null && isset($this->keep->project()->keys()[$key])) {
            throw new Refused(409, "Someone already added [{$key}]. Nothing was saved. Close this and choose the key in the table.", 'changed');
        }

        // Adding a key never asks where the value is now, so it can't know this.
        if ($rule !== null && $fields->text('was') === 'none' && $this->standing($environment, $key, $this->history($environment, $key))['state'] === 'locked') {
            throw new Refused(409, "[{$environment->definition->parent}] is locked, so Keep can't tell whether [{$key}] has a value there. Nothing was saved.", 'locked');
        }

        $this->ensureUnchanged($environment, $key, $fields);
        $this->ensureStillHidden($key, $fields);

        $before = $this->keep->project()->keys();
        $note = $environment->set($key, $value, $rule === null ? null : $this->ruleFrom($key, $rule));
        ($this->log)("Set [{$key}] in [{$environment->name()}].");

        return ['note' => $note, 'project_changed' => $before != $this->keep->project()->keys()];
    }

    /** @return array<string, mixed> */
    private function delete(Fields $fields): array
    {
        $key = $fields->text('key');
        $environment = $this->environment($fields);

        $this->confirmProtected($environment, $fields);
        $this->ensureUnchanged($environment, $key, $fields);

        $environment->delete($key);
        ($this->log)("Deleted [{$key}] from [{$environment->name()}].");

        return ['note' => null, 'project_changed' => false];
    }

    /** @return array<string, mixed> */
    private function restore(Fields $fields): array
    {
        $key = $fields->text('key');
        $version = $fields->text('version');
        $environment = $this->environment($fields);

        $this->confirmProtected($environment, $fields);
        $this->ensureUnchanged($environment, $key, $fields);
        $this->ensureStillHidden($key, $fields);

        // After a value is deleted, a store can use the same numbers again.
        foreach ($this->history($environment, $key) as $earlier) {
            if ($earlier->id === $version && ! hash_equals($this->versionMark($environment, $key, $earlier), $fields->text('mark'))) {
                throw new Refused(409, "Version [{$version}] of [{$key}] is another value now. Nothing was restored. Close this and open it again.");
            }
        }

        $before = $this->keep->project()->keys();
        $note = $environment->restore($key, $version);
        ($this->log)("Restored [{$key}] in [{$environment->name()}] to version [{$version}].");

        return ['note' => $note, 'project_changed' => $before != $this->keep->project()->keys()];
    }

    /** @return array<string, mixed> */
    private function rule(Fields $fields): array
    {
        $key = $fields->text('key');
        $was = $fields->group('was');

        $now = $this->keep->project()->keys()[$key] ?? null;

        if ($now?->toArray() !== ($was === null ? null : $this->ruleFrom($key, $was)->toArray())) {
            throw new Refused(409, "Someone changed the settings of [{$key}] while you had them open. Nothing was saved.", 'changed');
        }

        $this->keep->project()->changeKey($this->ruleFrom($key, $fields));
        ($this->log)("Changed [{$key}] in keep.json.");

        return ['note' => null, 'project_changed' => true];
    }

    /** @return array<string, mixed> */
    private function forget(Fields $fields): array
    {
        $key = $fields->text('key');

        if ($fields->optionalText('confirm') !== $key) {
            throw new Refused(422, "Type {$key} to delete it everywhere.", 'confirm');
        }

        $was = $fields->group('was');
        $changed = array_filter(
            $this->marks($key),
            // Nothing gets deleted where it's locked.
            fn (string $mark, int|string $name) => $mark !== 'locked' && $mark !== ($was?->optionalText((string) $name) ?? 'none'),
            ARRAY_FILTER_USE_BOTH,
        );

        if ($changed !== []) {
            throw new Refused(409, "Someone changed [{$key}] in [".implode('], [', array_keys($changed)).'] while you had it open. Nothing was deleted.', 'changed');
        }

        $locked = $this->keep->deleteEverywhere($key);
        ($this->log)($locked === []
            ? "Deleted [{$key}] everywhere."
            : "Deleted [{$key}], except from [".implode('], [', $locked)."], which this login can't open.");

        return ['note' => null, 'project_changed' => $locked === [], 'locked' => $locked];
    }

    private function environment(Fields $fields): Environment
    {
        return $this->keep->environment($fields->text('environment'));
    }

    private function ruleFrom(string $key, Fields $fields): KeyRule
    {
        return new KeyRule($key, $fields->flag('plain'), $fields->flag('optional'), $fields->texts('only'));
    }

    /** The page asks for the name too, but this is the check that counts. */
    private function confirmProtected(Environment $environment, Fields $fields): void
    {
        if ($environment->definition->protected && $fields->optionalText('confirm') !== $environment->name()) {
            throw new Refused(422, "[{$environment->name()}] is protected. Type its name first.", 'confirm');
        }
    }

    /** Stops a save that would silently replace someone else's. */
    private function ensureUnchanged(Environment $environment, string $key, Fields $fields): void
    {
        if (! hash_equals($this->standing($environment, $key, $this->history($environment, $key))['was'], $fields->text('was'))) {
            throw new Refused(409, "Someone changed [{$key}] in [{$environment->name()}] while you had it open. Nothing was saved.", 'changed');
        }
    }

    /** Stops a save where commands would show a value that the page still calls a secret. */
    private function ensureStillHidden(string $key, Fields $fields): void
    {
        if ($this->plain($key) && ! $fields->flag('plain')) {
            throw new Refused(409, "[{$key}] isn't a secret any more, so commands would show this value. Nothing was saved.", 'changed');
        }
    }

    /** Whether commands show its value without being asked. */
    private function plain(string $key): bool
    {
        return $this->keep->project()->keys()[$key]->plain ?? false;
    }

    /** @return list<Version> newest first; empty if this environment has no value of its own */
    private function history(Environment $environment, string $key): array
    {
        try {
            return $environment->history($key);
        } catch (KeyNotFound) {
            return [];
        }
    }

    /**
     * Whether this environment has a value of its own now. A deleted one can still have a history.
     *
     * @param  list<Version>  $history
     *
     * @phpstan-assert-if-true non-empty-list<Version> $history
     */
    private function held(array $history): bool
    {
        return $history !== [] && ! $history[0]->deleted;
    }

    /**
     * Where the value is now, and a mark for it. The mark tells one value from another without showing
     * either, or which places have the same one. An environment without a value of its own gets the mark
     * of the one it uses.
     *
     * @param  list<Version>  $history
     * @return array{state: 'set'|'inherited'|'locked'|'none', was: string}
     */
    private function standing(Environment $environment, string $key, array $history): array
    {
        if ($this->held($history)) {
            return ['state' => 'set', 'was' => $this->mark($environment->name(), $key, $history[0]->value ?? $history[0]->id)];
        }

        if ($environment->parent === null) {
            return ['state' => 'none', 'was' => 'none'];
        }

        try {
            $shared = $this->standing($environment->parent, $key, $this->history($environment->parent, $key));
        } catch (Locked|LoginExpired) {
            return ['state' => 'locked', 'was' => 'locked'];
        }

        return $shared['state'] === 'set' ? ['state' => 'inherited', 'was' => $shared['was']] : $shared;
    }

    /** @return array<array-key, string> a mark for the value each environment holds itself, by its name */
    private function marks(string $key): array
    {
        $marks = [];

        foreach ($this->keep->environments() as $environment) {
            try {
                $history = $this->history($environment, $key);
                $marks[$environment->name()] = $this->held($history) ? $this->mark($environment->name(), $key, $history[0]->value ?? $history[0]->id) : 'none';
            } catch (Locked|LoginExpired) {
                $marks[$environment->name()] = 'locked';
            }
        }

        return $marks;
    }

    private function versionMark(Environment $environment, string $key, Version $version): string
    {
        return $this->mark($environment->name(), $key, $version->id, $version->value ?? '');
    }

    private function mark(string ...$parts): string
    {
        return hash_hmac('sha256', implode("\0", $parts), $this->secret);
    }
}
