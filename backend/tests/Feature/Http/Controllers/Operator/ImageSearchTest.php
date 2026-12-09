<?php

use App\Enums\PrintJobStatus;
use App\Models\Business;
use App\Models\Location;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\Images\PixabayClient;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake('local');
    config(['services.pixabay.key' => 'test-key']);
    $this->business = onBusiness(Business::factory()->create(['price_bw' => 1, 'price_color_half' => 5, 'price_color_full' => 7]));
    $this->location = Location::factory()->create(['business_id' => $this->business->id]);
    $this->printer = Printer::factory()->create(['location_id' => $this->location->id, 'supports_color' => true]);
    $this->operator = User::factory()->create(['business_id' => $this->business->id]);
});

/**
 * Pixabay answering a search with N images, and the images themselves.
 */
function fakePixabay(int $hits = 8): void
{
    Http::fake([
        'pixabay.com/api/*' => Http::response(['total' => $hits, 'totalHits' => $hits, 'hits' => array_map(fn (int $i): array => [
            'id' => 1000 + $i, 'pageURL' => "https://pixabay.com/illustrations/x-{$i}/", 'tags' => 'aparato, digestivo',
            'webformatURL' => "https://pixabay.com/get/web{$i}.png", 'largeImageURL' => "https://pixabay.com/get/large{$i}.jpg",
            'imageWidth' => 1920, 'imageHeight' => 1280, 'user' => 'autor',
        ], range(1, $hits))]),
        'pixabay.com/get/*' => Http::response(photoJpeg(200, 30, 30, 1280, 853)),
    ]);
}

it('finds 5 images with SafeSearch, in Spanish, and remembers the search for a day', function () {
    fakePixabay();

    $this->actingAs($this->operator)
        ->getJson(route('operator.print-jobs.images', ['q' => '  aparato   digestivo ', 'tipo' => 'ilustracion']))
        ->assertOk()
        ->assertJsonCount(5, 'results')
        ->assertJsonPath('results.0', [
            'id' => 1001, 'thumb' => 'https://pixabay.com/get/web1.png', 'width' => 1920, 'height' => 1280,
            'tags' => 'aparato, digestivo', 'user' => 'autor', 'page' => 'https://pixabay.com/illustrations/x-1/',
        ]);
    $this->getJson(route('operator.print-jobs.images', ['q' => 'Aparato digestivo']))->assertJsonCount(5, 'results');

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['q'] === 'aparato digestivo' && $request['safesearch'] === 'true'
        && $request['lang'] === 'es' && $request['image_type'] === 'illustration' && $request['per_page'] === PixabayClient::RESULTS
        && $request['key'] === 'test-key');
});

it('says so when Pixabay does not answer', function () {
    Http::fake(['pixabay.com/*' => Http::response(['error' => 'down'], 500)]);

    $this->actingAs($this->operator)
        ->getJson(route('operator.print-jobs.images', ['q' => 'volcán']))
        ->assertStatus(503)
        ->assertJsonPath('message', 'Pixabay no respondió. Intenta otra vez en un momento.');
});

it('prints the chosen images as photos', function () {
    fakePixabay();
    $this->actingAs($this->operator)->getJson(route('operator.print-jobs.images', ['q' => 'aparato digestivo']));

    $this->post(route('operator.print-jobs.store'), [
        'pixabay' => [1001, 1002], 'printer_id' => $this->printer->id, 'copies' => 1, 'duplex' => 'simplex',
        'color' => '1', 'images_per_sheet' => 2,
    ])->assertSessionHasNoErrors();

    $job = PrintJob::sole();
    expect($job)
        ->original_name->toBe('2 fotos, 2 por hoja')
        ->total_pages->toBe(1)
        ->status->toBe(PrintJobStatus::Queued)
        ->and(glob(storage_path('app/tmp/pixabay-*')))->toBe([]);
});

it('only prints images it found in a search', function () {
    fakePixabay();

    $this->actingAs($this->operator)->post(route('operator.print-jobs.store'), [
        'pixabay' => [999], 'printer_id' => $this->printer->id, 'copies' => 1, 'duplex' => 'simplex',
    ])->assertSessionHasErrors(['files' => 'Esa imagen ya no está en la búsqueda. Vuelve a buscarla.']);

    expect(PrintJob::count())->toBe(0);
    Http::assertNothingSent();
});

it('shows the search only when Pixabay is set up', function () {
    $this->actingAs($this->operator)->get(route('operator.print-jobs.index'))->assertSee('Buscar imagen');

    config(['services.pixabay.key' => null]);
    $this->actingAs($this->operator)->get(route('operator.print-jobs.index'))->assertDontSee('Buscar imagen');
});
