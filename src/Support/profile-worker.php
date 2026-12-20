<?php

use Brume\Support\ProfileDispatcher;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

if (PHP_SAPI !== 'cli' || $argc !== 4) {
    exit(1);
}

require dirname($argv[3], 2).'/autoload.php';

[$query, $form, $cookies, $server, $body, $files] = unserialize(stream_get_contents(STDIN), ['allowed_classes' => [stdClass::class]]);
array_walk_recursive($files, static function (&$file) {
    // The parent has checked isValid(). Preserve that provenance across Request::file():
    // converting a Symfony base file again would try is_uploaded_file() in the child CLI.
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
