<?php

namespace GoftinoBridge;

use GoftinoBridge\Console\RetryCommand;
use GoftinoBridge\Console\SetupCommand;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\ServiceProvider;

class GoftinoBridgeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->mergeConfigFrom(__DIR__ . '/../config/goftino-bridge.php', 'goftino-bridge');
        $this->app->scoped(Settings::class);
    }

    public function boot(): void
    {
        $this->loadRoutesFrom(__DIR__ . '/../routes/webhooks.php');
        $this->loadMigrationsFrom(__DIR__ . '/../database/migrations');

        if ($this->app->runningInConsole()) {
            $this->commands([SetupCommand::class, RetryCommand::class]);
            $this->publishes([__DIR__ . '/../config/goftino-bridge.php' => config_path('goftino-bridge.php')], 'goftino-bridge-config');
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command('goftino:retry')->everyMinute()->withoutOverlapping(10);
            });
        }
    }
}
