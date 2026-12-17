<?php

namespace Brume\Support;

use Closure;
use Illuminate\Container\Container;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use LogicException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Entry point for sequential workers. The host supplies the profile (from a trusted
 * listener or authenticated gateway), never an unchecked Host header or query value.
 * The factory returns a fresh, unbooted app for each dispatch. Disable route caching.
 */
final class ProfileDispatcher
{
    private static bool $active = false;

    public function __construct(private readonly array $factories) {}

    public function dispatch(string $profile, Request $request): Response
    {
        $factory = $this->factories[$profile] ?? null;
        if (! $factory instanceof Closure || ! preg_match('/^[a-z][a-z0-9_-]*$/D', $profile)) {
            return new Response('', 404);
        }
        if (self::$active) {
            throw new LogicException('Concurrent profile dispatch requires isolated workers.');
        }

        $previous = Container::getInstance();
        $facade = Facade::getFacadeApplication();
        $resolver = Model::getConnectionResolver();
        $events = Model::getEventDispatcher();
        self::$active = true;
        try {
            Facade::clearResolvedInstances();
            Model::clearBootedModels();
            $app = $factory();
            if (! $app instanceof Application || $app === $previous || $app->hasBeenBootstrapped()) {
                throw new LogicException('Provide a fresh, unbooted Laravel application.');
            }
            $app->afterBootstrapping(LoadConfiguration::class, function (Application $app) use ($profile) {
                if (is_file($app->getCachedRoutesPath())) {
                    throw new LogicException('Disable shared route caching for dynamic profiles.');
                }
                $app['config']->set('brume.app', $profile);
            });
            $kernel = $app->make(Kernel::class);
            $response = $kernel->handle($request);
            $kernel->terminate($request, $response);

            return $response;
        } finally {
            Model::clearBootedModels();
            $resolver ? Model::setConnectionResolver($resolver) : Model::unsetConnectionResolver();
            $events ? Model::setEventDispatcher($events) : Model::unsetEventDispatcher();
            Facade::clearResolvedInstances();
            Facade::setFacadeApplication($facade);
            Container::setInstance($previous);
            self::$active = false;
        }
    }
}
