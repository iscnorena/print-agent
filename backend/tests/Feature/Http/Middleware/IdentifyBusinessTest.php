<?php

use App\Models\Business;

beforeEach(fn () => config(['printing.base_domain' => 'papelerias.test']));

it('shows "not available" on hosts without an active business instead of the platform pages', function (string $url) {
    Business::factory()->inactive()->create(['subdomain' => 'cerrada']);

    $this->get($url)
        ->assertNotFound()
        ->assertSee('Esta página no está disponible')
        ->assertDontSee('Administración de la plataforma');
})->with([
    'unknown subdomain, admin' => 'http://otra.papelerias.test/admin',
    'unknown subdomain, login' => 'http://otra.papelerias.test/login',
    'deactivated business, customer page' => 'http://cerrada.papelerias.test/subir',
    'foreign host' => 'http://ejemplo.com/login',
]);

it('still serves the platform on the bare base domain', function () {
    $this->get('http://papelerias.test/login')
        ->assertOk()
        ->assertSee('Administración de la plataforma');
});

it('still serves an active business on its subdomain', function () {
    $business = Business::factory()->create(['subdomain' => 'gabbana']);
    $business->locations()->create(['name' => 'Matriz']);

    $this->get('http://gabbana.papelerias.test/subir')->assertOk();
});

it('leaves the agent API alone on any host', function () {
    $this->getJson('http://otra.papelerias.test/api/agent/jobs/next')->assertUnauthorized();
});
