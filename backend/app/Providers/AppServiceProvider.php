<?php

namespace App\Providers;

use App\Models\Business;
use App\Models\LogoOrder;
use App\Models\Order;
use App\Models\PrintJob;
use App\Models\Translation;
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
        // An "Apoyo" shop's operators work at their host's address, on their own counter.
        $counter = function (): Business {
            abort_unless(app()->bound(Business::class), 404);
            $business = app(Business::class);

            return auth()->user()?->counterAt($business) ?? $business;
        };

        Route::bind('printJob', fn (string $id): PrintJob => PrintJob::query()->forBusiness($counter())->findOrFail($id));

        // Translations ordered at the counter's shop, or that it translates for others.
        Route::bind('translation', fn (string $id): Translation => Translation::query()->visibleTo($counter())->whereNotNull('folio')->findOrFail($id));

        // Animated logos, only for the shop that charges them.
        Route::bind('logoOrder', fn (string $id): LogoOrder => LogoOrder::query()->where('provider_id', $counter()->id)->findOrFail($id));

        // Same for WhatsApp orders.
        Route::bind('order', fn (string $id): Order => Order::query()->where('business_id', $counter()->id)->findOrFail($id));
    }
}
