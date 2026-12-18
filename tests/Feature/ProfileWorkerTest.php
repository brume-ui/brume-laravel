<?php

use Brume\Support\ProfileWorker;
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
