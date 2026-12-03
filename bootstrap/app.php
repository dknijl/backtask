<?php

use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(using: function (): void {
        if (config('plane.runtime') === 'pilot') {
            require base_path('routes/auth.php');
            return;
        }
        require base_path('routes/native.php');
        require base_path('routes/work-items.php');
        require base_path('routes/pages.php');
        require base_path('routes/assets.php');
        require base_path('routes/space.php');
        require base_path('routes/web.php');
    })
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->encryptCookies(except: ['XSRF-TOKEN']);
        $middleware->trustProxies(headers: Request::HEADER_X_FORWARDED_FOR);
        $middleware->trimStrings(except: ['new_password', 'old_password',
            static fn(Request $request) => $request->is('api/workspaces/*/projects/*/wiki','api/workspaces/*/projects/*/wiki/*')]);
    })
    ->withSchedule(function (Schedule $schedule): void {
        $schedule->command('plane:publish-membership-mail')->everyMinute()->onOneServer();
        $schedule->command('plane:publish-account-notices')->everyMinute()->onOneServer();
        if (config('plane.runtime') === 'pilot' && config('plane.notification_driver') === 'laravel') {
            $schedule->command('plane:publish-issue-digests')->everyFiveMinutes()->onOneServer();
        }
        if (config('plane.runtime') === 'native') {
            $schedule->command('plane:index-attachments')->everyMinute()->onOneServer();
            App\Maintenance\StoredSchedules::register($schedule);
        }
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->respond(static function (Symfony\Component\HttpFoundation\Response $response, Throwable $exception, Request $request) {
            if (config('plane.runtime') === 'native' && $request->isMethod('GET') && !$request->expectsJson()
                && !$request->is('api','api/*','auth/*','live/*','internal/*','build/*','assets/*','storage/*','static/*')
                && in_array($response->getStatusCode(), [403,404,500,503], true)) {
                $status = $response->getStatusCode();
                $screen = match ($status) {403=>'web-forbidden',404=>'web-not-found',503=>'web-maintenance',default=>'web-error'};
                $id = (string) Illuminate\Support\Str::uuid();
                Illuminate\Support\Facades\Log::notice('Browser error response', ['reference'=>$id, 'status'=>$status, 'route'=>$request->route()?->getName(), 'exception'=>$exception::class]);
                $headers = ['Cache-Control'=>'private, no-store','X-Request-Id'=>$id];
                if ($retry = $response->headers->get('Retry-After')) $headers['Retry-After'] = $retry;
                return response()->view('surface', ['surface'=>'web','boot'=>['screen'=>$screen,'locale'=>'ja','errorReference'=>$id]],$status,$headers);
            }
            return $response;
        });
        $exceptions->shouldRenderJsonWhen(static fn (Request $request) =>
            $request->is('api', 'api/*', 'auth', 'auth/*', 'live/*') || $request->expectsJson());
    })
    ->create();
