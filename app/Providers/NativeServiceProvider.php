<?php

namespace App\Providers;

use App\Database\NativeMigrateCommand;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use App\Database\LocalInstallation;
use App\Database\PlaneSQLiteConnector;
use App\Runtime\ServeCommand;
use Illuminate\Console\Events\CommandStarting;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Foundation\Console\ServeCommand as FrameworkServeCommand;
use Illuminate\Support\ServiceProvider;

final class NativeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        if (config('plane.runtime') === 'native') {
            $this->app->singleton('db.connector.sqlite', PlaneSQLiteConnector::class);
            $this->app->extend(MigrateCommand::class, static fn ($command, $app) => new NativeMigrateCommand($app['migrator'], $app[Dispatcher::class]));
            $this->app->extend(FrameworkServeCommand::class, static fn () => new ServeCommand());
        }
    }

    public function boot(): void
    {
        if (config('plane.runtime') === 'native') {
            Event::listen(\Illuminate\Foundation\Http\Events\RequestHandled::class, \App\Backtask\OperationAudit::class);
            \Illuminate\Support\Facades\View::composer('surface', \App\Backtask\WorkspaceMode::class);
            if (config('database.default') === 'sqlite') {
                LocalInstallation::loadKey();
            }
            Event::listen(CommandStarting::class, static function (CommandStarting $event): void {
                if ($event->command === 'serve' && config('database.default') === 'sqlite') {
                    LocalInstallation::prepare(DB::connection(), true);
                }
            });
            $this->loadMigrationsFrom(database_path('native-migrations'));
        }
    }
}
