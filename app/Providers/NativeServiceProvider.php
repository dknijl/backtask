<?php

namespace App\Providers;

use App\Database\NativeMigrateCommand;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Database\Console\Migrations\MigrateCommand;
use App\Database\PlaneSQLiteConnector;
use App\Runtime\ServeCommand;
use Illuminate\Support\Facades\Event;
use Illuminate\Foundation\Console\ServeCommand as FrameworkServeCommand;
use Illuminate\Support\ServiceProvider;

final class NativeServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        $this->app->singleton('db.connector.sqlite', PlaneSQLiteConnector::class);
        $this->app->extend(MigrateCommand::class, static fn ($command, $app) => new NativeMigrateCommand($app['migrator'], $app[Dispatcher::class]));
        $this->app->extend(FrameworkServeCommand::class, static fn () => new ServeCommand());
    }

    public function boot(): void
    {
        Event::listen(\Illuminate\Foundation\Http\Events\RequestHandled::class, \App\Backtask\OperationAudit::class);
        \Illuminate\Support\Facades\View::composer('surface', \App\Backtask\WorkspaceMode::class);
        $this->loadMigrationsFrom(database_path('native-migrations'));
    }
}
