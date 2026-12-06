<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        channels: __DIR__.'/../routes/channels.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->alias([
            'admin'                  => \App\Http\Middleware\AdminMiddleware::class,
            'superadmin'             => \App\Http\Middleware\SuperAdminMiddleware::class,
            'admin_or_superadmin'    => \App\Http\Middleware\AdminOrSuperAdminMiddleware::class,
            'superadmin_or_contable' => \App\Http\Middleware\SuperAdminOrContableMiddleware::class,
            'role'                   => \App\Http\Middleware\CheckUserType::class,
            'throttle.sensitive'     => \App\Http\Middleware\ThrottleSensitiveRoutes::class,
        ]);

        $middleware->validateCsrfTokens(except: [
            'pago/*',
            'talento/pago/*',
            'negociaciones/pago/*',
            'fe/*',
            'logout',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        // Global reportable to log all other exceptions to database
        $exceptions->report(function (Throwable $e) {
            try {
                if (app()->bound(\App\Services\ErrorLogService::class)) {
                    $service = app(\App\Services\ErrorLogService::class);
                    $reference = $service->report($e);
                    
                    if (app()->bound('request')) {
                        $request = app('request');
                        if (method_exists($request, 'attributes')) {
                            $request->attributes->set('error_reference', $reference);
                        }
                    }
                }
            } catch (Throwable $ignore) {}
        });

        // Custom renderer for non-validation / non-404 / non-session-expired exceptions
        $exceptions->render(function (Throwable $e, \Illuminate\Http\Request $request) {
            // Token mismatch (expired session / CSRF token)
            if ($e instanceof \Illuminate\Session\TokenMismatchException) {
                if ($request->expectsJson() || $request->is('api/*')) {
                    return response()->json([
                        'success' => false,
                        'message' => 'La sesión expiró, vuelva a iniciar sesión',
                        'redirect' => route('login'),
                    ], 419);
                }
                return redirect()->route('login')->with('message', 'Tu sesión expiró. Por favor inicia sesión nuevamente.');
            }

            // If request expects JSON or is API / DGII FE reception endpoint, let default JSON handler run
            if ($request->expectsJson() || $request->is('api/*') || $request->is('fe/*')) {
                return;
            }

            // GET accidental a rutas POST/PATCH/DELETE (ej. tras expirar sesión y redirigir desde login)
            if ($e instanceof \Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException && $request->isMethod('GET')) {
                $target = $request->is('admin/dgii/*') ? route('admin.dgii.index') : url()->previous('/');
                return redirect($target)->with('error', 'La sesión había expirado o se recargó una acción. Intenta nuevamente.');
            }

            // Exceptions we don't want to show the custom "Oops" page for
            if ($e instanceof \Illuminate\Validation\ValidationException || 
                $e instanceof \Symfony\Component\HttpKernel\Exception\NotFoundHttpException ||
                $e instanceof \Illuminate\Auth\AuthenticationException) {
                return;
            }

            // Retrieve reference from request attributes (set in report() above)
            $reference = method_exists($request, 'attributes') 
                ? $request->attributes->get('error_reference') 
                : null;

            // Fallback: report it now if it hasn't been reported
            if (!$reference && !($e instanceof \Symfony\Component\HttpKernel\Exception\HttpException && $e->getStatusCode() < 500)) {
                try {
                    if (app()->bound(\App\Services\ErrorLogService::class)) {
                        $service = app(\App\Services\ErrorLogService::class);
                        $reference = $service->report($e);
                    }
                } catch (Throwable $ignore) {}
            }

            return response()->view('errors.custom', [
                'error_reference' => $reference
            ], 500);
        });
    })->create();
