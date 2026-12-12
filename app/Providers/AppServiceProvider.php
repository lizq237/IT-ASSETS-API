<?php

namespace App\Providers;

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

    public function boot(): void{
        \App\Models\Asset::observe(\App\Observers\AssetObserver::class);
        \App\Models\User::observe(\App\Observers\UserObserver::class);
    }
}
