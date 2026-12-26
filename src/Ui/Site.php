<?php

declare(strict_types=1);

namespace STS\Keep\Ui;

use Closure;
use STS\Keep\EnvironmentDefinition;
use STS\Keep\Exceptions\KeepException;
use STS\Keep\Keep;
use STS\Keep\Lock;
use STS\Keep\Project;
use Throwable;

/** Decides who gets an answer. The page itself is open, because it holds no secrets. */
final class Site
{
    private const FILES = [
        '/' => ['index.html', 'text/html; charset=utf-8'],
        '/app.css' => ['app.css', 'text/css; charset=utf-8'],
        '/app.js' => ['app.js', 'text/javascript; charset=utf-8'],
        '/lib.js' => ['lib.js', 'text/javascript; charset=utf-8'],
        '/panel.js' => ['panel.js', 'text/javascript; charset=utf-8'],
        '/icon.svg' => ['icon.svg', 'image/svg+xml'],
    ];

    /** The one this page was opened for. */
    private readonly Project $project;

    /** @var array<array-key, list<string|null>> where each environment was when this first saw it */
    private array $places = [];

    /** Signs the marks. The page never gets it, or it could use a mark to test guesses at a value. */
    private readonly string $secret;

    /**
     * @param  string  $address  the only host it answers to
     * @param  Closure(string): void  $log  tells the person at the terminal what happened
     */
    public function __construct(
        private readonly Keep $keep,
        #[\SensitiveParameter] private readonly string $token,
        private readonly string $address,
        private readonly Closure $log,
    ) {
        $this->project = $keep->project();
        $this->places = array_map($this->place(...), $this->project->environments());
        $this->secret = random_bytes(32);
    }

    public function handle(Request $request): Response
    {
        // A website can point its own name at 127.0.0.1, but the browser still sends that name here.
        if ($request->header('Host') !== $this->address) {
            return Response::text(403, "Open http://{$this->address} instead.");
        }

        if (str_starts_with($request->path, '/api/')) {
            return $this->act($request);
        }

        if ($request->path === '/hello') {
            return $this->greet($request->header('X-Keep-Nonce'));
        }

        [$file, $type] = self::FILES[$request->path] ?? [null, ''];

        return match (true) {
            $file === null => Response::text(404, 'Not found.'),
            $request->method !== 'GET' => Response::text(405, 'Use GET.'),
            default => new Response(200, (string) file_get_contents(dirname(__DIR__, 2)."/resources/ui/{$file}"), $type),
        };
    }

    /**
     * Proves to the page that this is the Keep it was opened for. After Keep stops, another program can
     * get the same port, and the page must not send it a value.
     */
    private function greet(string $nonce): Response
    {
        return preg_match('/^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$/D', $nonce) === 1
            ? Response::text(200, hash_hmac('sha256', "keep-ui:{$nonce}", $this->token))
            : Response::text(400, 'Send a UUID as X-Keep-Nonce.');
    }

    private function act(Request $request): Response
    {
        try {
            $this->ensureAllowed($request);

            $action = substr($request->path, 5);
            $fields = Fields::fromJson($request->body);
            $run = fn () => $this->actions()->run($action, $fields);

            // Nobody else may save between checking that nothing changed and changing it.
            return Response::json(200, in_array($action, Actions::CHANGES, true) ? Lock::on($this->project->directory, $run) : $run());
        } catch (Refused $e) {
            return Response::json($e->status, ['message' => $e->getMessage(), 'reason' => $e->reason]);
        } catch (KeepException $e) {
            return Response::json(422, ['message' => $e->getMessage(), 'reason' => null]);
        } catch (Throwable $e) {
            // The message could hold a value, so only say where it happened.
            ($this->log)('Keep has a bug: '.$e::class.' at '.basename($e->getFile()).":{$e->getLine()}.");

            return Response::json(500, ['message' => 'Something went wrong inside Keep. Look in the terminal for where.', 'reason' => null]);
        }
    }

    /** Reads keep.json again each time, but keeps the stores so nobody has to unlock a login twice. */
    private function actions(): Actions
    {
        $keep = new Keep($this->project->directory, $this->keep->stores, $this->keep->cloud);
        $now = $keep->project();

        if ([$now->directory, $now->app, $now->store] !== [$this->project->directory, $this->project->app, $this->project->store]) {
            throw new Refused(409, 'keep.json is for another project now. Stop keep ui and start it again.');
        }

        foreach ($now->environments() as $name => $environment) {
            $this->places[$name] ??= $this->place($environment);

            if ($this->place($environment) !== $this->places[$name]) {
                throw new Refused(409, "[{$name}] has another region, account or parent in keep.json now. Stop keep ui and start it again.");
            }
        }

        return new Actions($keep, $this->secret, $this->log);
    }

    /** @return list<string|null> where its values are */
    private function place(EnvironmentDefinition $environment): array
    {
        return [$environment->region, $environment->account, $environment->parent];
    }

    private function ensureAllowed(Request $request): void
    {
        if (! hash_equals($this->token, $request->header('X-Keep-Token'))) {
            throw new Refused(401, 'This page no longer has access. Open the address in your terminal again.', 'token');
        }

        if ($request->method !== 'POST') {
            throw new Refused(405, 'Use POST.');
        }

        if ($request->header('Content-Type') !== 'application/json') {
            throw new Refused(400, 'Send JSON.');
        }
    }
}
