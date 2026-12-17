<?php

use Brume\Support\ProfileDispatcher;
use Illuminate\Http\Request;

if (PHP_SAPI !== 'cli' || $argc !== 4) {
    exit(1);
}

require dirname($argv[3], 2).'/autoload.php';

[$query, $form, $cookies, $server, $body] = unserialize(stream_get_contents(STDIN), ['allowed_classes' => false]);
$request = new Request($query, $form, [], $cookies, [], $server, $body);
$dispatcher = new ProfileDispatcher([$argv[2] => static fn () => require $argv[1]]);
$response = $dispatcher->dispatch($argv[2], $request);
if ($response->getContent() === false) {
    throw new RuntimeException('Route streamed or file responses directly to a dedicated worker.');
}
fwrite(STDOUT, serialize([$response->getStatusCode(), $response->headers->all(), $response->getContent()]));
