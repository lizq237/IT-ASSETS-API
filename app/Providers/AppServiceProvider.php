<?php

namespace App\Providers;

use App\Models\Asset;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Location;
use App\Models\User;
use App\Observers\AssetObserver;
use App\Observers\CatalogObserver;
use App\Observers\UserObserver;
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
        foreach ([Category::class, Brand::class, Location::class, Asset::class] as $model) {
            $model::observe(CatalogObserver::class);
        }

        Asset::observe(AssetObserver::class);
        User::observe(UserObserver::class);
    }
}
