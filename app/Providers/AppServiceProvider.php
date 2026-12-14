<?php

namespace App\Providers;

use Illuminate\Auth\Events\Login;
use Illuminate\Auth\Events\Logout;
use Illuminate\Support\Facades\Event;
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

    public function boot(): void
    {
        \App\Models\File::observe(\App\Observers\FileObserver::class);

        Event::listen(function (Logout $event) {
            /** @var \Illuminate\Database\Eloquent\Model|null $user */
            $user = $event->user;
            if (!$user) {
                return;
            }

            $name = $user->name ?? 'User';
            activity()
                ->useLog('authentication')
                ->event('logout')
                ->performedOn($user)
                ->causedBy($user)
                ->withProperties([
                    'action' => 'Logout',
                    'causer_name' => $user->name ?? null,
                    'causer_email' => $user->email ?? null,
                    'ip' => request()->ip(),
                    'user_agent' => request()->userAgent(),
                ])
                ->log("{$name} logged out from " . request()->ip());
        });
    }
}
