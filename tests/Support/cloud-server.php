<?php

// A small stand-in for the Laravel Cloud API, run by PHP's built-in web server. See FakeCloud.

$file = getenv('FAKE_CLOUD_STATE');
$state = json_decode(file_get_contents($file), true);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
$body = json_decode(file_get_contents('php://input'), true);
$token = str_replace('Bearer ', '', $_SERVER['HTTP_AUTHORIZATION'] ?? '');

$state['requests'][] = ['method' => $_SERVER['REQUEST_METHOD'], 'path' => $path, 'body' => $body, 'token' => $token];

function answer(array $state, mixed $data, int $status = 200, array $headers = []): never
{
    file_put_contents(getenv('FAKE_CLOUD_STATE'), json_encode($state));
    http_response_code($status);
    header('Content-Type: application/json');
    array_map(header(...), $headers);
    echo is_string($data) ? $data : json_encode($data);
    exit;
}

foreach ($state['answers'] as $match => $answer) {
    if ($match === "{$_SERVER['REQUEST_METHOD']} {$path}") {
        answer($state, $answer['body'], $answer['status'], $answer['headers'] ?? []);
    }
}

if (! isset($state['organizations'][$token])) {
    answer($state, ['message' => 'Unauthenticated.'], 401);
}

/** Lists one item on each page, so every page has to be read. */
function listing(array $state, string $path, string $type, array $items): never
{
    $page = (int) ($_GET['page'] ?? 1);
    $item = array_slice($items, $page - 1, 1);
    $next = $page < count($items) ? "http://{$_SERVER['HTTP_HOST']}{$path}?page=".($page + 1) : null;

    answer($state, [
        'data' => array_map(fn ($item) => ['id' => $item['id'], 'type' => $type, 'attributes' => ['name' => $item['name'], 'slug' => $item['slug']]], $item),
        'links' => ['next' => $next],
    ]);
}

$apps = $state['organizations'][$token];

if ($path === '/api/applications') {
    listing($state, $path, 'applications', $apps);
}

foreach ($apps as $app) {
    if ($path === "/api/applications/{$app['id']}/environments") {
        listing($state, $path, 'environments', $app['environments']);
    }

    foreach ($app['environments'] as $environment) {
        $id = $environment['id'];

        if ($path === "/api/environments/{$id}" && $_SERVER['REQUEST_METHOD'] === 'GET') {
            answer($state, ['data' => ['id' => $id, 'type' => 'environments', 'attributes' => [
                'name' => $environment['name'],
                'environment_variables' => array_map(
                    fn ($key, $value) => ['key' => $key, 'value' => $value],
                    array_keys($state['variables'][$id] ?? []),
                    $state['variables'][$id] ?? [],
                ),
            ]]]);
        }

        if ($path === "/api/environments/{$id}/variables" && $body['method'] === 'set') {
            $state['variables'][$id] = array_filter(array_replace($state['variables'][$id], $state['spoils']), is_string(...));

            foreach ($body['variables'] as $variable) {
                $state['variables'][$id][$variable['key']] = $state['trims'] ? trim($variable['value']) : $variable['value'];
            }

            answer($state, ['data' => []]);
        }

        if ($path === "/api/environments/{$id}/variables/delete") {
            $state['variables'][$id] = $state['keeps'] ? $state['variables'][$id] : array_diff_key($state['variables'][$id], array_flip($body['keys']));

            answer($state, ['data' => []]);
        }
    }
}

answer($state, ['message' => 'Not found.'], 404);
