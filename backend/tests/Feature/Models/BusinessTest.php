<?php

use App\Models\Business;

beforeEach(fn () => config(['printing.base_domain' => 'papelerias.mx']));

describe('resolveFromHost', function () {
    it('finds a business by its subdomain', function () {
        $business = Business::factory()->create(['subdomain' => 'gabbana']);

        expect(Business::resolveFromHost('Gabbana.papelerias.mx')?->id)->toBe($business->id);
    });

    it('finds a business by its custom domain', function () {
        $business = Business::factory()->create(['custom_domain' => 'gabbana.com.mx']);

        expect(Business::resolveFromHost('gabbana.com.mx')?->id)->toBe($business->id);
    });

    it('finds none on the bare base domain, deeper subdomains, unknown or inactive businesses', function (string $host) {
        Business::factory()->create(['subdomain' => 'gabbana']);
        Business::factory()->inactive()->create(['subdomain' => 'cerrada']);

        expect(Business::resolveFromHost($host))->toBeNull();
    })->with([
        'base domain' => 'papelerias.mx',
        'nested' => 'x.gabbana.papelerias.mx',
        'unknown' => 'otra.papelerias.mx',
        'inactive' => 'cerrada.papelerias.mx',
        'foreign' => 'gabbana.example.com',
    ]);
});

it('builds URLs on its own host', function () {
    config(['app.url' => 'http://papelerias.mx:8000']);

    expect(Business::factory()->make(['subdomain' => 'gabbana'])->url('/subir'))->toBe('http://gabbana.papelerias.mx:8000/subir')
        ->and(Business::factory()->make(['custom_domain' => 'gabbana.com.mx'])->url('subir'))->toBe('https://gabbana.com.mx/subir');
});

it('signs previews with its own text, or its name', function () {
    expect(Business::factory()->make(['name' => 'Gabbana', 'watermark_text' => 'Papelería Gabbana'])->watermarkText())->toBe('Papelería Gabbana')
        ->and(Business::factory()->make(['name' => 'Gabbana', 'watermark_text' => null])->watermarkText())->toBe('Gabbana');
});

it('knows whether white button text is readable on its color', function (string $color, bool $readable) {
    expect(Business::factory()->make(['primary_color' => $color])->hasReadableButtons())->toBe($readable);
})->with([
    'fuchsia' => ['#C8157A', true],
    'navy' => ['#141821', true],
    'yellow' => ['#FFD60A', false],
    'light pink' => ['#F9A8D4', false],
]);
