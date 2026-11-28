<?php

use App\Models\Business;
use App\Models\Customer;
use Illuminate\Database\UniqueConstraintViolationException;

it('lets the same WhatsApp user be a customer of two businesses', function () {
    $attributes = ['wa_id' => '5217441234521', 'phone' => '7441234521'];

    $first = Business::factory()->create()->customers()->create($attributes);
    $second = Business::factory()->create()->customers()->create($attributes);

    expect($first->id)->not->toBe($second->id)
        ->and(Customer::count())->toBe(2);
});

it('keeps the WhatsApp id unique within a business', function () {
    $business = Business::factory()->create();
    $business->customers()->create(['wa_id' => '5217441234521', 'phone' => '7441234521']);

    $business->customers()->create(['wa_id' => '5217441234521', 'phone' => '7449998877']);
})->throws(UniqueConstraintViolationException::class);
