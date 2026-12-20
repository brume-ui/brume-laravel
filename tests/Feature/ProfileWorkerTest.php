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
