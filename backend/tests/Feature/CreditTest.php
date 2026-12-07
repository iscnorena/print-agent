<?php

use App\Models\Business;
use App\Models\User;

beforeEach(function () {
    $this->business = onBusiness(Business::factory()->create());
});

it('credits the developer on the public pages', function (string $route) {
    $this->get(route($route))
        ->assertOk()
        ->assertSee('Desarrollado por', false)
        ->assertSee('<a href="https://allsytems.tech/?utm_source=impresiones&amp;utm_medium=credito" target="_blank" rel="noopener">All Systems</a>', false);
})->with(['customer.uploads.create', 'login', 'legal.privacy', 'legal.data-deletion']);

it('keeps the credit off the counter once signed in', function () {
    $operator = User::factory()->create(['business_id' => $this->business->id]);

    $this->actingAs($operator)->get(route('operator.print-jobs.index'))
        ->assertOk()
        ->assertDontSee('Desarrollado por');
});
