<?php

namespace Deva7mad\LaravelCouriersEg;

use Deva7mad\LaravelCouriersEg\Console\StatusesCommand;
use Deva7mad\LaravelCouriersEg\Contracts\CallLogger;
use Deva7mad\LaravelCouriersEg\Contracts\CarrierSettings;
use Deva7mad\LaravelCouriersEg\Http\WebhookController;
use Deva7mad\LaravelCouriersEg\Learning\StatusLearner;
use Deva7mad\LaravelCouriersEg\Logging\LogChannelCallLogger;
use Deva7mad\LaravelCouriersEg\Logging\NullCallLogger;
use Deva7mad\LaravelCouriersEg\Routing\CourierRouter;
use Deva7mad\LaravelCouriersEg\Settings\ConfigCarrierSettings;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;

class CouriersEgServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__.'/../config/couriers-eg.php', 'couriers-eg');

        // Your own bindings (registered after this provider) replace these.
        $this->app->bind(CarrierSettings::class, ConfigCarrierSettings::class);
        $this->app->bind(CallLogger::class, function (Application $app) {
            $channel = $app['config']->get('couriers-eg.log_channel');

            return $channel ? new LogChannelCallLogger($app['log'], (string) $channel) : new NullCallLogger;
        });

        // Scoped: CarrierHttp holds the reference of the call in progress (Octane-safe).
        $this->app->scoped(CarrierHttp::class, fn (Application $app) => new CarrierHttp(
            $app->make(CallLogger::class),
            (int) $app['config']->get('couriers-eg.timeout', 20),
        ));

        $this->app->singleton(CarrierManager::class);
        $this->app->alias(CarrierManager::class, 'couriers-eg');

        // No per-request state in either: the learner keeps what it learns in the cache.
        $this->app->singleton(StatusLearner::class);
        $this->app->bind(CourierRouter::class);
    }

    public function boot(): void
    {
        $this->loadTranslationsFrom(__DIR__.'/../lang', 'couriers-eg');

        if ($this->app['config']->get('couriers-eg.webhooks.enabled')) {
            Route::post(rtrim((string) $this->app['config']->get('couriers-eg.webhooks.path'), '/').'/{carrier}', WebhookController::class)
                ->middleware((array) $this->app['config']->get('couriers-eg.webhooks.middleware', []))
                ->name('couriers-eg.webhook');
        }

        // registered outside the console too, so Artisan::call('couriers:statuses') works from a request or a job
        $this->commands([StatusesCommand::class]);

        if ($this->app->runningInConsole()) {
            $this->publishes([__DIR__.'/../config/couriers-eg.php' => config_path('couriers-eg.php')], 'couriers-eg-config');
            $this->publishes([__DIR__.'/../lang' => $this->app->langPath('vendor/couriers-eg')], 'couriers-eg-lang');
        }
    }
}
