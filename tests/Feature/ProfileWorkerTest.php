<?php

use Brume\Support\ProfileWorker;
use Illuminate\Http\Request;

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
    } finally {
        unlink($bootstrap);
    }
});
