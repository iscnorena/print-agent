<?php

use App\Models\Business;
use App\Models\User;

/*
| Opening /login with a session already open goes to the account's own page,
| not to the customers' upload page.
*/

test('an operator who is already logged in goes from the login page to the counter', function (): void {
    $business = Business::factory()->create(['subdomain' => 'gabbana']);
    $operator = User::factory()->for($business)->create();

    $this->actingAs($operator)->get($business->url('/login'))->assertRedirect($business->url('/print'));
    $this->actingAs($operator)->get($business->url('/print'))->assertOk();
});

test('a superadmin who is already logged in goes from the login page to the admin', function (): void {
    $this->actingAs(User::factory()->superadmin()->create())->get('/login')->assertRedirect(route('admin.businesses.index'));
});
