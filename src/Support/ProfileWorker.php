<?php

namespace Brume\Support;

use Composer\Autoload\ClassLoader;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;

/**
 * One clean PHP runtime per request. Only server configuration can choose the bootstrap.
 *
 * A failure carries the child's exit code and the end of its stderr, never the request or the command
 * line. That text is whatever the child wrote: log it, do not show it to a client.
 */
final class ProfileWorker
{
    /** Bytes of the child's stderr kept for a failure message: its end, where the cause usually is. */
    private const STDERR_TAIL = 4096;

    private readonly string $php;

    /** @param  string|null  $php  the CLI binary; null is the running one under the CLI, else `php` from PATH */
    public function __construct(
        private readonly array $bootstraps,
        ?string $php = null,
        private readonly int $timeout = 60,
    ) {
        // Under FPM or a web server module PHP_BINARY is not a CLI binary, and the worker script needs one.
        $this->php = $php ?? (PHP_SAPI === 'cli' && PHP_BINARY !== '' ? PHP_BINARY : 'php');
    }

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
        $stderr = '';
        $fail = static function (string $reason, bool $timedOut = false, ?\Throwable $previous = null) use ($process, &$stderr): \RuntimeException {
            // A child stopped here did not choose its exit code, so none is reported for it.
            $code = $timedOut || $process->isRunning() ? null : $process->getExitCode();
            $process->stop(0);
            $tail = trim(mb_scrub(substr($stderr.$process->getIncrementalErrorOutput(), -self::STDERR_TAIL)));

            return new \RuntimeException($reason.($code === null ? '' : " (exit code $code)").'.'.($tail === '' ? '' : ' stderr: '.$tail), 0, $previous);
        };
        // stdout is the framed response; stderr is kept aside, bounded, for a failure message.
        $chunks = (static function () use ($process, &$stderr): \Generator {
            foreach ($process->getIterator() as $type => $data) {
                if ($type === Process::ERR) {
                    $stderr = substr($stderr.$data, -self::STDERR_TAIL);
                } else {
                    yield $data;
                }
            }
        })();
        $timeout = fn (string $where) => 'Profile worker timed out after '.$this->timeout.' seconds'.$where;
        $buffer = '';
        try {
            while ($chunks->valid()) {
                $buffer .= $chunks->current();
                $length = strlen($buffer) >= 4 ? unpack('N', $buffer)[1] : null;
                if ($length > 1048576) {
                    throw $fail('Invalid profile header');
                }
                if ($length !== null && strlen($buffer) >= $length + 4) {
                    $meta = unserialize(substr($buffer, 4, $length), ['allowed_classes' => false]);
                    if (! is_array($meta) || count($meta) !== 3) {
                        throw $fail('Invalid profile metadata');
                    }
                    [$status,$headers,$stream] = $meta;
                    $read = static function () use ($chunks, $process, $buffer, $length, $fail, $timeout): \Generator {
                        try {
                            yield substr($buffer, 4 + $length);
                            for ($chunks->next(); $chunks->valid(); $chunks->next()) {
                                yield $chunks->current();
                            }
                            if ($process->wait() !== 0) {
                                throw $fail('Profile worker failed');
                            }
                        } catch (ProcessTimedOutException $e) {
                            throw $fail($timeout(''), true, $e);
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
        } catch (ProcessTimedOutException $e) {
            throw $fail($timeout(' before sending headers'), true, $e);
        }
        throw $fail('Profile worker failed before sending headers');
    }
}
