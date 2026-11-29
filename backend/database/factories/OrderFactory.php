<?php

namespace Database\Factories;

use App\Enums\Channel;
use App\Enums\OrderStatus;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<Order>
 */
class OrderFactory extends Factory
{
    /**
     * Define the model's default state.
     *
     * @return array<string, mixed>
     */
    public function definition(): array
    {
        return [
            'location_id' => Location::factory(),
            'business_id' => fn (array $attributes) => Location::find($attributes['location_id'])->business_id,
            'customer_id' => fn (array $attributes) => Customer::factory()->create(['business_id' => $attributes['business_id']])->id,
            'channel' => Channel::WhatsApp,
            'status' => OrderStatus::Collecting,
            'last_file_at' => now(),
        ];
    }
}
