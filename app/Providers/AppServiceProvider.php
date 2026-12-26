<?php

namespace App\Providers;

use App\Models\User;
use Illuminate\Auth\Access\Response;
use Illuminate\Auth\Events\Login;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        RateLimiter::for('login', fn (Request $request) => Limit::perMinute(5)
            ->by(mb_strtolower((string) $request->string('email')->trim()).'|'.$request->ip()));

        Gate::define('admin', fn (User $user) => $user->isAdmin()
            ? Response::allow()
            : Response::deny('Acesso restrito a administradores.'));

        // Vale também para o retorno pelo "lembrar de mim", que recria a sessão sem passar pelo login
        Event::listen(Login::class, function (Login $event): void {
            session(['active_account_id' => $event->user->account_id]);
        });
    }
}
