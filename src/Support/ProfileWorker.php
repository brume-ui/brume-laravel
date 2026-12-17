<?php

namespace Brume\Support;

use Composer\Autoload\ClassLoader;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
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
        if ($request->files->count()) {
            throw new \InvalidArgumentException('Route multipart files directly to a dedicated worker.');
        }
        $process = new Process([$this->php, __DIR__.'/profile-worker.php', realpath($file), $profile,
            (new \ReflectionClass(ClassLoader::class))->getFileName()]);
        $process->setTimeout($this->timeout);
        $process->setInput(serialize([$request->query->all(), $request->request->all(),
            $request->cookies->all(), $request->server->all(), $request->getContent()]));
        $process->start();

        return $process;
    }

    public function finish(Process $process): Response
    {
        if ($process->wait() !== 0) {
            throw new \RuntimeException('Profile worker failed.');
        }
        $data = unserialize($process->getOutput(), ['allowed_classes' => false]);
        if (! is_array($data) || count($data) !== 3) {
            throw new \RuntimeException('Invalid profile response.');
        }
        [$status, $headers, $body] = $data;

        return new Response($body, $status, $headers);
    }
}
