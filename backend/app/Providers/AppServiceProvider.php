<?php

namespace App\Providers;

use App\Models\Business;
use App\Models\Order;
use App\Models\PrintJob;
use Illuminate\Support\Facades\Route;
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
        // A counter only ever sees its own business's jobs: another business's job is a 404.
        Route::bind('printJob', function (string $id): PrintJob {
            abort_unless(app()->bound(Business::class), 404);

            return PrintJob::query()->forBusiness(app(Business::class))->findOrFail($id);
        });

        // Same for WhatsApp orders.
        Route::bind('order', function (string $id): Order {
            abort_unless(app()->bound(Business::class), 404);

            return Order::query()->where('business_id', app(Business::class)->id)->findOrFail($id);
        });
    }
}
