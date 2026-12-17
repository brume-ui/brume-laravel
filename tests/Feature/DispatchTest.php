<?php

namespace Brume\Tests\Feature;

use Brume\Support\AppProfile;
use Brume\Support\ProfileDispatcher;
use Brume\Tests\TestCase;
use Illuminate\Config\Repository;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

final class DispatchTest extends TestCase
{
    public function test_restores_the_outer_app_after_sequential_profiles_and_exceptions(): void
    {
        $parent = app();
        $factory = function () {
            $app = new Application(__DIR__.'/../..');
            $app->instance('config', new Repository([
                'database' => ['connections' => ['sales' => [], 'support' => []]],
                'brume' => ['apps' => ['sales' => ['connection' => 'sales'], 'support' => ['connection' => 'support']]],
            ]));
            $kernel = \Mockery::mock(Kernel::class);
            $kernel->shouldReceive('handle')->once()->andReturnUsing(function () use ($app) {
                $app['events']->dispatch('bootstrapped: '.LoadConfiguration::class, [$app]);
                AppProfile::apply($app['config']);

                return new Response($app['config']->get('session.cookie'));
            });
            $kernel->shouldReceive('terminate')->once();
            $app->instance(Kernel::class, $kernel);

            return $app;
        };
        $router = new ProfileDispatcher(['sales' => $factory, 'support' => $factory,
            'fail' => fn () => throw new \RuntimeException('failed')]);
        $request = Request::create('/?profile=support');
        foreach (['sales', 'support', 'sales'] as $profile) {
            self::assertSame("brume_{$profile}_session", $router->dispatch($profile, $request)->getContent());
            self::assertSame($parent, app());
        }
        self::assertSame(404, $router->dispatch('unknown', $request)->getStatusCode());
        try {
            $router->dispatch('fail', $request);
            self::fail('Expected exception');
        } catch (\RuntimeException $exception) {
            self::assertSame('failed', $exception->getMessage());
        }
        self::assertSame($parent, app());
    }
}
