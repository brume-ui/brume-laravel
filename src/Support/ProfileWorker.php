<?php

namespace Brume\Support;

use Composer\Autoload\ClassLoader;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Process;

/** One clean PHP runtime per request. Only server configuration can choose the bootstrap. */
final class ProfileWorker
{
    public function __construct(
        private readonly array $bootstraps,
        private readonly string $php = 'php',
        private readonly int $timeout = 60,
    ) {}

    public function start(string $profile, Request $request): Process
    {
        $file = $this->bootstraps[$profile] ?? null;
        if (! is_string($file) || ! is_file($file) || ! preg_match('/^[a-z][a-z0-9_-]*$/D', $profile)) {
            throw new \InvalidArgumentException('Unknown profile.');
        }
        $files = $request->files->all();
        array_walk_recursive($files, static function (&$file) {
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                throw new \InvalidArgumentException('Invalid upload.');
            }
            $file = (object) ['path' => $file->getPathname(), 'name' => $file->getClientOriginalName(), 'mime' => $file->getClientMimeType()];
        });
        $process = new Process([$this->php, __DIR__.'/profile-worker.php', realpath($file), $profile,
            (new \ReflectionClass(ClassLoader::class))->getFileName()]);
        $process->setTimeout($this->timeout);
        $process->setInput(serialize([$request->query->all(), $request->request->all(),
            $request->cookies->all(), $request->server->all(), $request->getContent(), $files]));
        $process->start();

        return $process;
    }

    public function finish(Process $process): Response
    {
        $chunks = $process->getIterator(Process::ITER_SKIP_ERR);
        $buffer = '';
        while ($chunks->valid()) {
            $buffer .= $chunks->current();
            $length = strlen($buffer) >= 4 ? unpack('N', $buffer)[1] : null;
            if ($length > 1048576) {
                throw new \RuntimeException('Invalid profile header.');
            }
            if ($length !== null && strlen($buffer) >= $length + 4) {
                $meta = unserialize(substr($buffer, 4, $length), ['allowed_classes' => false]);
                if (! is_array($meta) || count($meta) !== 3) {
                    throw new \RuntimeException('Invalid profile metadata.');
                }
                [$status,$headers,$stream] = $meta;
                $read = static function () use ($chunks, $process, $buffer, $length): \Generator {
                    try {
                        yield substr($buffer, 4 + $length);
                        for ($chunks->next(); $chunks->valid(); $chunks->next()) {
                            yield $chunks->current();
                        }
                        if ($process->wait() !== 0) {
                            throw new \RuntimeException('Profile worker failed.');
                        }
                    } finally {
                        if ($process->isRunning()) {
                            $process->stop();
                        }
                    }
                };
                if ($stream) {
                    return new StreamedResponse(static function () use ($read) {
                        foreach ($read() as $chunk) {
                            echo $chunk;
                        }
                    }, $status, $headers);
                }

                return new Response(implode('', iterator_to_array($read(), false)), $status, $headers);
            }
            $chunks->next();
        }
        throw new \RuntimeException('Profile worker failed before sending headers.');
    }
}
