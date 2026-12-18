<?php

use Brume\Support\ProfileDispatcher;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\File\UploadedFile;

if (PHP_SAPI !== 'cli' || $argc !== 4) {
    exit(1);
}

require dirname($argv[3], 2).'/autoload.php';

[$query, $form, $cookies, $server, $body, $files] = unserialize(stream_get_contents(STDIN), ['allowed_classes' => [stdClass::class]]);
array_walk_recursive($files, static function (&$file) {
    $file = new UploadedFile($file->path, $file->name, $file->mime, UPLOAD_ERR_OK, true);
});
$request = new Request($query, $form, [], $cookies, $files, $server, $body);
$dispatcher = new ProfileDispatcher([$argv[2] => static fn () => require $argv[1]]);
$response = $dispatcher->dispatch($argv[2], $request);
$response->prepare($request);
$meta = serialize([$response->getStatusCode(), $response->headers->all(), $response->getContent() === false]);
fwrite(STDOUT, pack('N', strlen($meta)).$meta);
fflush(STDOUT);
$response->sendContent();
