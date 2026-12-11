<?php

namespace Voikit\Laravel;

use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\ServiceProvider;
use Voikit\Contracts\ShopAdapter;
use Voikit\Contracts\Store;
use Voikit\Store\PdoStore;
use Voikit\Sync\Worker;

/**
 * Laravel 6 and later: config/voikit.php, the worker's tables (encrypted
 * credentials), the live-questions route, the commands, and what a request
 * queued sent right after its response.
 *
 *   php artisan voikit:pair <code> [--host=]     connect
 *   php artisan voikit:work                      every minute (schedule it)
 *   php artisan voikit:sync [stream]             a full sync now
 *   php artisan voikit:status                    what the admin page shows
 *   php artisan voikit:disconnect
 */
class VoikitServiceProvider extends ServiceProvider
{
    public function register()
    {
        $this->mergeConfigFrom(__DIR__ . '/config/voikit.php', 'voikit');

        $this->app->singleton(Store::class, function () {
            $connection = DB::connection(config('voikit.connection'));

            return new PdoStore(
                $connection->getPdo(),
                $connection->getTablePrefix() . config('voikit.table_prefix', 'voikit_'),
                ['credentials'],
                function ($plain) {
                    return Crypt::encryptString($plain);
                },
                function ($sealed) {
                    return Crypt::decryptString($sealed);
                }
            );
        });

        $this->app->singleton(Worker::class, function ($app) {
            $class = config('voikit.adapter');

            if (!$class) {
                throw new \RuntimeException('Set voikit.adapter to your Voikit\\Contracts\\ShopAdapter class');
            }

            /** @var ShopAdapter $adapter */
            $adapter = $app->make($class);

            return new Worker($adapter, $app->make(Store::class), null, [
                'connector' => (array) config('voikit.connector'),
                'log' => function ($level, $message, array $context) {
                    Log::log($level, '[voikit] ' . $message, $context);
                },
            ]);
        });
    }

    public function boot()
    {
        $this->publishes([__DIR__ . '/config/voikit.php' => config_path('voikit.php')], 'voikit-config');
        $this->loadMigrationsFrom(__DIR__ . '/migrations');

        if ($path = config('voikit.ops_path')) {
            Route::post(trim($path, '/') . '/{op?}', [OpsController::class, 'handle'])->where('op', '.*')->name('voikit.ops');
        }

        if ($this->app->runningInConsole()) {
            $this->commands([
                Commands\PairCommand::class,
                Commands\WorkCommand::class,
                Commands\SyncCommand::class,
                Commands\StatusCommand::class,
                Commands\DisconnectCommand::class,
            ]);
        }

        // what this request queued goes out after the response
        $this->app->terminating(function () {
            if (!config('voikit.deliver_now', true) || !$this->app->resolved(Worker::class)) {
                return;
            }
            try {
                $worker = $this->app->make(Worker::class);
                if ($worker->queuedThisRequest) {
                    $worker->queuedThisRequest = false;
                    $worker->flush(5);
                }
            } catch (\Throwable $e) {
                Log::warning('[voikit] flush: ' . $e->getMessage());
            }
        });
    }
}
