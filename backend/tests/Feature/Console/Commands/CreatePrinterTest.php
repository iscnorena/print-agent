<?php

use App\Models\Business;
use App\Models\Location;
use App\Models\Printer;

it('creates the printer and its location in the only business and prints a working token', function () {
    $business = Business::factory()->create();

    $this->artisan('printer:create', ['name' => 'Brother casa', '--location' => 'Casa', '--color' => true])
        ->expectsOutputToContain('Agent token')
        ->assertSuccessful();

    $printer = Printer::sole();
    expect($printer)
        ->name->toBe('Brother casa')
        ->supports_color->toBeTrue()
        ->location->name->toBe('Casa')
        ->location->business_id->toBe($business->id);
});

it('reuses an existing location with the same name in that business', function () {
    $location = Location::factory()->create(['name' => 'Matriz']);

    $this->artisan('printer:create', ['name' => 'Epson'])->assertSuccessful();

    expect(Location::count())->toBe(1)
        ->and(Printer::sole()->location_id)->toBe($location->id)
        ->and(Printer::sole()->supports_color)->toBeFalse();
});

it('uses the business named by --business when there are several', function () {
    Business::factory()->create();
    $gabbana = Business::factory()->create(['subdomain' => 'gabbana']);

    $this->artisan('printer:create', ['name' => 'Epson', '--business' => 'gabbana'])->assertSuccessful();

    expect(Printer::sole()->location->business_id)->toBe($gabbana->id);
});

it('fails when there are several businesses and none is named', function () {
    Business::factory()->count(2)->create();

    $this->artisan('printer:create', ['name' => 'Epson'])->assertFailed();

    expect(Printer::count())->toBe(0);
});
