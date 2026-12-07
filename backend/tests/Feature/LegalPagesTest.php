<?php

use App\Models\Business;

it('shows the privacy notice and the data deletion steps on the platform domain', function () {
    config(['privacy.owner' => 'Papelería Gabbana', 'privacy.email' => 'privacidad@example.com']);

    $this->get(route('legal.privacy'))
        ->assertOk()
        ->assertSee('Aviso de privacidad')
        ->assertSee('Papelería Gabbana')
        ->assertSee('privacidad@example.com')
        ->assertSee(route('legal.data-deletion'), false);

    $this->get(route('legal.data-deletion'))
        ->assertOk()
        ->assertSee('Cómo borrar tus datos')
        ->assertSee('mailto:privacidad@example.com', false);
});

it('serves the pages on a print shop host with its file retention days', function () {
    $business = Business::factory()->create(['subdomain' => 'gabbana', 'file_retention_days' => 5]);
    $host = 'http://gabbana.'.config('printing.base_domain');

    $this->get($host.'/privacidad')->assertOk()->assertSee($business->name)->assertSee('5 días');
    $this->get($host.'/eliminar-datos')->assertOk()->assertSee('5 días');
});
