<?php

use App\Models\Business;

it('registers a business at its subdomain', function () {
    $this->artisan('business:create', ['name' => 'Papelería Gabbana', 'subdomain' => 'Gabbana', '--color' => '#2457d6'])
        ->expectsOutputToContain('gabbana.')
        ->assertSuccessful();

    expect(Business::sole())
        ->name->toBe('Papelería Gabbana')
        ->subdomain->toBe('gabbana')
        ->primary_color->toBe('#2457D6');
});

it('warns when white text would be hard to read on the color', function () {
    $this->artisan('business:create', ['name' => 'Amarilla', 'subdomain' => 'amarilla', '--color' => '#FFD60A'])
        ->expectsOutputToContain('hard to read')
        ->assertSuccessful();
});

it('rejects a reserved or taken subdomain', function (string $subdomain) {
    Business::factory()->create(['subdomain' => 'gabbana']);

    $this->artisan('business:create', ['name' => 'Otra', 'subdomain' => $subdomain])->assertFailed();

    expect(Business::count())->toBe(1);
})->with(['reserved' => 'admin', 'taken' => 'gabbana', 'invalid' => 'con espacios']);
