<?php

use Brume\Support\ProfileWorker;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;

it('isolates overlapping requests in separate runtimes', function () {
    $bootstrap = tempnam(sys_get_temp_dir(), 'profile');
    file_put_contents($bootstrap, <<<'BOOT'
<?php
$app = new Illuminate\Foundation\Application(getcwd());
$app->instance('config', new Illuminate\Config\Repository);
$app->instance(Illuminate\Contracts\Http\Kernel::class, new class($app) {
    public function __construct(private $app) {}
    public function handle($request) {
        $this->app['events']->dispatch('bootstrapped: '.Illuminate\Foundation\Bootstrap\LoadConfiguration::class, [$this->app]);
        if ($request->hasFile('docs.0')) {
            $file = $request->file('docs.0');
            return new Symfony\Component\HttpFoundation\StreamedResponse(static function () use ($file) {
                echo $file->getClientOriginalName().':';
                readfile($file->getPathname());
            },201,['X-Upload'=>'ok']);
        }
        if ($request->query('download')) {
            return new Symfony\Component\HttpFoundation\BinaryFileResponse(__FILE__);
        }
        return new Symfony\Component\HttpFoundation\Response($this->app['config']->get('brume.app').':'.$request->query('id'));
    }
    public function terminate($request, $response) {}
});
return $app;
BOOT);
    try {
        $pool = new ProfileWorker(['sales' => $bootstrap, 'support' => $bootstrap], PHP_BINARY);
        $a = $pool->start('sales', Request::create('/?id=1'));
        $b = $pool->start('support', Request::create('/?id=2'));
        expect($pool->finish($b)->getContent())->toBe('support:2')
            ->and($pool->finish($a)->getContent())->toBe('sales:1');
        $file = UploadedFile::fake()->createWithContent('sample.txt', str_repeat('x', 200000));
        $stream = $pool->finish($pool->start('sales', Request::create('/', 'POST', [], [], ['docs' => [$file]])));
        expect($stream->getStatusCode())->toBe(201)->and($stream->headers->get('X-Upload'))->toBe('ok');
        ob_start();
        $stream->sendContent();
        expect(ob_get_clean())->toBe('sample.txt:'.str_repeat('x', 200000));
        $download = $pool->finish($pool->start('sales', Request::create('/?download=1')));
        ob_start();
        $download->sendContent();
        expect(ob_get_clean())->toBe(file_get_contents($bootstrap));
    } finally {
        unlink($bootstrap);
    }
});

it('isolates matching identities across concurrent real application workers and rejects cookie replay', function () {
    $fs = new Filesystem;
    $dir = sys_get_temp_dir().'/brume-profile-'.bin2hex(random_bytes(8));
    foreach (['bootstrap/cache', 'config', 'shared-sessions', 'storage/framework/views'] as $path) {
        $fs->ensureDirectoryExists($dir.'/'.$path);
    }
    $bootstrap = $dir.'/app.php';
    copy(__DIR__.'/../fixtures/profile-worker-bootstrap.php', $bootstrap);
    $pool = new ProfileWorker(['sales' => $bootstrap, 'support' => $bootstrap], PHP_BINARY, 20);
    $jobs = $cookies = [];
    $profiles = ['sales' => 'A', 'support' => 'B'];
    try {
        foreach ($profiles as $profile => $name) {
            touch($dir.'/'.$profile.'.sqlite');
            // Keep PHP's temporary fixture alive until the child process has read it.
            $uploads[$profile] = UploadedFile::fake()->createWithContent('same.txt', 'file-'.$name);
            $jobs[$profile] = $pool->start($profile, Request::create('/'.$profile.'/probe?profile=ignored', 'POST', ['name' => $name], [], [
                'file' => $uploads[$profile],
            ]));
        }
        foreach ($jobs as $profile => $job) {
            $responses[$profile] = $pool->finish($job);
        }
        foreach ($profiles as $profile => $name) {
            $response = $responses[$profile];
            expect($response->getStatusCode())->toBe(200, $response->getContent());
            $cookie = $response->headers->getCookies()[0];
            $cookies[$cookie->getName()] = $cookie->getValue();
            expect($cookie->getName())->toBe('brume_'.$profile.'_session');
        }
        foreach ($profiles as $profile => $name) {
            $other = $profile === 'sales' ? 'support' : 'sales';
            $read = fn ($path, $jar) => $pool->finish($pool->start($profile, Request::create('/'.$path.'/probe', 'GET', [], $jar)));
            expect($read($other, $cookies)->getStatusCode())->toBe(404);
            $replay = $read($profile, ['brume_'.$profile.'_session' => $cookies['brume_'.$other.'_session']]);
            expect($replay->getStatusCode())->toBe(401)->and(json_decode($replay->getContent(), true))->toBe(['marker' => null]);
            expect($responses[$profile]->headers->getCookies()[0]->getPath())->toBe('/'.$profile);
            foreach ([$responses[$profile], $read($profile, $cookies)] as $result) {
                expect(json_decode($result->getContent(), true))->toBe([
                    'formId' => $profile.':users', 'gridId' => $profile.':users',
                    'attachment' => 'file-'.$name, 'attachmentGuard' => 'brume_'.$profile,
                    'profile' => $profile, 'guard' => 'brume_'.$profile, 'identity' => 1,
                    'record' => $name, 'draft' => $name, 'cache' => $name, 'file' => 'file-'.$name, 'temp' => $name, 'marker' => $profile,
                ]);
            }
        }
    } finally {
        foreach ($jobs as $job) {
            if ($job->isRunning()) {
                $job->stop();
            }
        }
        $fs->deleteDirectory($dir);
    }
});

/** Runs one request against a throwaway bootstrap file holding $code, with $handle as the kernel's handle() body. */
function profileWorkerRun(string $code, ?string $handle = null, array $worker = [], bool $send = false): string
{
    $bootstrap = tempnam(sys_get_temp_dir(), 'profile');
    file_put_contents($bootstrap, $handle === null ? "<?php\n".$code : <<<BOOT
<?php
$code
\$app = new Illuminate\Foundation\Application(getcwd());
\$app->instance('config', new Illuminate\Config\Repository);
\$app->instance(Illuminate\Contracts\Http\Kernel::class, new class {
    public function handle(\$request) { $handle }
    public function terminate(\$request, \$response) {}
});
return \$app;
BOOT);
    try {
        $pool = new ProfileWorker(['sales' => $bootstrap], ...$worker);
        // A secret in the request must never reach the failure message.
        $response = $pool->finish($pool->start('sales', Request::create('/?token=request-secret', 'POST', ['password' => 'request-secret'])));
        ob_start();
        try {
            $response->sendContent();
        } finally {
            $content = ob_get_clean();
        }

        return $content;
    } finally {
        unlink($bootstrap);
    }
}

it('uses the running CLI binary by default', function () {
    // With nothing on PATH, a bare `php` cannot start; the default must not depend on it.
    $path = getenv('PATH');
    putenv('PATH='.sys_get_temp_dir().'/brume-no-such-bin');
    try {
        expect(profileWorkerRun('', 'return new Symfony\Component\HttpFoundation\Response(PHP_BINARY);'))->toBe(PHP_BINARY);
    } finally {
        putenv('PATH='.$path);
    }
});

it('reports the exit code and stderr of a worker that fails before its headers', function () {
    expect(fn () => profileWorkerRun('fwrite(STDERR, "database unavailable\n"); exit(3);'))
        ->toThrow(function (RuntimeException $e) {
            expect($e->getMessage())->toBe('Profile worker failed before sending headers (exit code 3). stderr: database unavailable')
                ->not->toContain('request-secret');
        });
});

it('reports an uncaught bootstrap error from stderr, not as a broken frame', function () {
    expect(fn () => profileWorkerRun('throw new DomainException("bootstrap exploded");'))
        ->toThrow(function (RuntimeException $e) {
            expect($e->getMessage())->toStartWith('Profile worker failed before sending headers (exit code 255). stderr: ')
                ->toContain('DomainException', 'bootstrap exploded')
                ->not->toContain('request-secret');
        });
});

it('keeps only the end of a long stderr', function () {
    expect(fn () => profileWorkerRun('fwrite(STDERR, str_repeat("x", 100000)."the end"); exit(1);'))
        ->toThrow(function (RuntimeException $e) {
            expect(strlen($e->getMessage()))->toBeLessThan(4500)->and($e->getMessage())->toEndWith('the end');
        });
});

it('reports a garbage frame and a short frame', function () {
    // A bad frame stops the child at once, so it may not have exited by itself yet: no exit code is promised.
    expect(fn () => profileWorkerRun('fwrite(STDERR, "not a frame"); echo str_repeat("garbage", 10); sleep(20);'))
        ->toThrow(RuntimeException::class, 'Invalid profile header. stderr: not a frame');
    expect(fn () => profileWorkerRun('$meta = serialize(["nope"]); echo pack("N", strlen($meta)).$meta; sleep(20);'))
        ->toThrow(RuntimeException::class, 'Invalid profile metadata.');
    expect(fn () => profileWorkerRun('echo "ab"; exit(0);'))
        ->toThrow(RuntimeException::class, 'Profile worker failed before sending headers (exit code 0).');
});

it('reports a worker that fails after its headers when the body is read', function () {
    $stream = 'return new Symfony\Component\HttpFoundation\StreamedResponse(function () { echo "partial"; fwrite(STDERR, "disk full"); exit(4); });';
    expect(fn () => profileWorkerRun('', $stream))
        ->toThrow(RuntimeException::class, 'Profile worker failed (exit code 4). stderr: disk full');
});

it('reports a timeout without the command line, before and after the headers', function () {
    $started = microtime(true);
    expect(fn () => profileWorkerRun('fwrite(STDERR, "still connecting"); sleep(20);', null, ['timeout' => 1]))
        ->toThrow(function (RuntimeException $e) {
            expect($e->getMessage())->toBe('Profile worker timed out after 1 seconds before sending headers. stderr: still connecting')
                ->not->toContain('profile-worker.php');
        });
    $stream = 'return new Symfony\Component\HttpFoundation\StreamedResponse(function () { echo "partial"; flush(); sleep(20); });';
    expect(fn () => profileWorkerRun('', $stream, ['timeout' => 1]))
        ->toThrow(RuntimeException::class, 'Profile worker timed out after 1 seconds.');
    expect(microtime(true) - $started)->toBeLessThan(10);
});
