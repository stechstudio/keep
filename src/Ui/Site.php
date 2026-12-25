<?php

declare(strict_types=1);

namespace STS\Keep\Ui;

use Closure;
use STS\Keep\Exceptions\KeepException;
use STS\Keep\Keep;
use Throwable;

/** Decides who gets an answer. The page itself is open, because it holds no secrets. */
final readonly class Site
{
    private const FILES = [
        '/' => ['index.html', 'text/html; charset=utf-8'],
        '/app.css' => ['app.css', 'text/css; charset=utf-8'],
        '/app.js' => ['app.js', 'text/javascript; charset=utf-8'],
        '/lib.js' => ['lib.js', 'text/javascript; charset=utf-8'],
        '/panel.js' => ['panel.js', 'text/javascript; charset=utf-8'],
        '/icon.svg' => ['icon.svg', 'image/svg+xml'],
    ];

    /** Signs the marks. The page never gets it, or it could use a mark to test guesses at a value. */
    private string $secret;

    /**
     * @param  string  $address  the only host it answers to
     * @param  Closure(string): void  $log  tells the person at the terminal what happened
     */
    public function __construct(
        private Keep $keep,
        #[\SensitiveParameter] private string $token,
        private string $address,
        private Closure $log,
    ) {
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

        [$file, $type] = self::FILES[$request->path] ?? [null, ''];

        return match (true) {
            $file === null => Response::text(404, 'Not found.'),
            $request->method !== 'GET' => Response::text(405, 'Use GET.'),
            default => new Response(200, (string) file_get_contents(dirname(__DIR__, 2)."/resources/ui/{$file}"), $type),
        };
    }

    private function act(Request $request): Response
    {
        try {
            $this->ensureAllowed($request);

            // Read keep.json again each time, but keep the stores so nobody has to unlock a login twice.
            $keep = new Keep($this->keep->directory, $this->keep->stores, $this->keep->cloud);

            return Response::json(200, (new Actions($keep, $this->secret, $this->log))->run(substr($request->path, 5), Fields::fromJson($request->body)));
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
