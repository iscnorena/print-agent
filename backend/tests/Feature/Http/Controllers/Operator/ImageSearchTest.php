<?php

use App\Enums\Channel;
use App\Enums\PrintJobStatus;
use App\Models\BankImage;
use App\Models\Business;
use App\Models\ImageSearch;
use App\Models\Location;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\Images\ImageBank;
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
    $this->search = fn (array $params) => $this->actingAs($this->operator)->getJson(route('operator.print-jobs.images', $params));
    $this->printImages = fn (array $keys, string $query = 'aparato digestivo') => $this->actingAs($this->operator)->post(route('operator.print-jobs.store'), [
        'images' => $keys, 'image_query' => $query, 'printer_id' => $this->printer->id, 'copies' => 1, 'duplex' => 'simplex', 'color' => '1', 'images_per_sheet' => 2,
    ]);
});

it('shows 6 images, and 6 more with "Buscar más", from one Pixabay call', function () {
    fakePixabay(12);

    ($this->search)(['q' => '  aparato   digestivo ', 'type' => 'illustration'])
        ->assertOk()
        ->assertJsonCount(6, 'results')
        ->assertJsonPath('results.0', ['key' => 'p1001', 'thumb' => 'https://pixabay.com/get/web1.jpg', 'tags' => 'aparato digestivo, cuerpo', 'uses' => 0]);
    ($this->search)(['q' => 'aparato digestivo', 'exclude' => ['p1001', 'p1002', 'p1003', 'p1004', 'p1005', 'p1006']])
        ->assertJsonPath('results.*.key', ['p1007', 'p1008', 'p1009', 'p1010', 'p1011', 'p1012']);

    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request): bool => $request['q'] === 'aparato digestivo' && $request['safesearch'] === 'true'
        && $request['lang'] === 'es' && $request['image_type'] === 'illustration' && $request['per_page'] === PixabayClient::PER_PAGE);
});

it('keeps printed images in the bank and finds them there first, least used first', function () {
    fakePixabay(8);
    ($this->search)(['q' => 'aparato digestivo']);

    ($this->printImages)(['p1001', 'p1002'])->assertSessionHasNoErrors();
    expect(PrintJob::sole())->original_name->toBe('2 fotos, 2 por hoja')->status->toBe(PrintJobStatus::Queued)
        ->and(BankImage::count())->toBe(2);
    $used = BankImage::firstWhere('source_id', '1001');
    $other = BankImage::firstWhere('source_id', '1002');
    expect(Storage::disk('local')->exists($used->path))->toBeTrue()
        ->and($used->keywords)->toContain(' aparato ')->toContain(' digestivo ');

    // 1001 printed once more: 1002 goes first now, and words of a new search are learned.
    ($this->printImages)(["b{$used->id}"], 'sistema digestivo')->assertSessionHasNoErrors();

    Http::fake(); // The bank answers by itself (Pixabay would only fill the rest).
    config(['services.pixabay.key' => null]);
    ($this->search)(['q' => 'sistema digestivo'])
        ->assertOk()
        ->assertJsonPath('results.*.key', ["b{$used->id}"]);
    ($this->search)(['q' => 'digestivos'])
        ->assertJsonPath('results.*.key', ["b{$other->id}", "b{$used->id}"])
        ->assertJsonPath('results.1.uses', 2)
        ->assertJsonPath('results.0.thumb', route('operator.print-jobs.images.thumb', $other));
    Http::assertNothingSent();

    $this->get(route('operator.print-jobs.images.thumb', $other))->assertOk()->assertHeader('Content-Type', 'image/jpeg');
});

it('counts the rotation per shop', function () {
    $image = BankImage::create([
        'source' => 'pixabay', 'source_id' => '7', 'kind' => 'illustration', 'path' => 'bank/7.jpg', 'thumb_path' => 'bank/7-thumb.jpg',
        'width' => 800, 'height' => 600, 'tags' => 'volcán', 'keywords' => ImageBank::keywords('volcán'),
    ]);
    $image->uses()->create(['business_id' => Business::factory()->create()->id, 'channel' => Channel::Web]);
    $image->uses()->create(['business_id' => $this->business->id, 'channel' => Channel::Web])->forceFill(['created_at' => now()->subDays(8)])->save();
    config(['services.pixabay.key' => null]);

    ($this->search)(['q' => 'volcanes'])->assertJsonPath('results.0.uses', 0);
});

it('tries again when the connection drops', function () {
    Http::fake([
        'pixabay.com/api/*' => Http::sequence()->pushFailedConnection()->push(['total' => 1, 'totalHits' => 1, 'hits' => [[
            'id' => 5, 'type' => 'photo', 'pageURL' => 'https://pixabay.com/photos/x-5/', 'tags' => 'volcán', 'webformatURL' => 'https://pixabay.com/get/w5.jpg',
            'largeImageURL' => 'https://pixabay.com/get/l5.jpg', 'imageWidth' => 1600, 'imageHeight' => 1200, 'user' => 'autor',
        ]]])->whenEmpty(Http::response(['total' => 0, 'totalHits' => 0, 'hits' => []])),
    ]);

    ($this->search)(['q' => 'volcán'])->assertOk()->assertJsonPath('results.*.key', ['p5']);
});

it('shows Mexican images first and leaves out holidays of other countries', function () {
    $hit = fn (int $id, string $tags): array => [
        'id' => $id, 'type' => 'illustration', 'pageURL' => "https://pixabay.com/x-{$id}/", 'tags' => $tags, 'webformatURL' => "https://pixabay.com/get/w{$id}.jpg",
        'largeImageURL' => "https://pixabay.com/get/l{$id}.jpg", 'imageWidth' => 1600, 'imageHeight' => 1200, 'user' => 'autor',
    ];
    Http::fake(['pixabay.com/api/*' => fn (Request $request) => Http::response(['hits' => match ($request['q']) {
        'mexico independence' => [$hit(1, 'angel of independence, mexico, north america')],
        'día de la independencia' => [$hit(2, 'cuatro de julio, estados unidos, independencia'), $hit(3, 'fuegos artificiales, usa'), $hit(4, 'grito, independencia'), $hit(1, 'méxico, bandera')],
        default => [],
    }])]);

    ($this->search)(['q' => 'día de la independencia'])->assertOk()->assertJsonPath('results.*.key', ['p1', 'p4']);
    Http::assertSent(fn (Request $request): bool => $request['q'] === 'mexico independence' && $request['lang'] === 'en');
    expect(ImageBank::foreign('bandera, usa', ['bandera', 'usa']))->toBeFalse(); // Asked for it.
});

it('knows which searches are about Mexico', function (string $search, ?string $query) {
    expect(ImageBank::mexicanQuery(ImageBank::words($search)))->toBe($query);
})->with([
    ['bandera de México', 'mexican flag'],
    ['Revolución Mexicana', 'mexican revolution'],
    ['día de muertos', 'day of the dead'],
    ['pirámides', 'mexico pyramid'],
    ['mapa de la república mexicana', 'mexican map'],
    ['independencia de Estados Unidos', null],
    ['bandera de Japón', null],
    ['aparato digestivo', null],
    ['mapa del mundo', null],
]);

it('brings portraits of historical figures from Wikimedia Commons, only free ones', function () {
    $file = fn (int $id, string $title, string $license, int $width = 900, int $height = 1200): array => [
        'pageid' => $id, 'index' => $id, 'title' => "File:{$title}",
        'imageinfo' => [[
            'width' => $width, 'height' => $height, 'descriptionurl' => "https://commons.wikimedia.org/wiki/File:{$id}",
            'url' => "https://upload.wikimedia.org/wikipedia/commons/a/ab/{$id}.jpg",
            'thumburl' => "https://thumb.wikimedia.org/wikipedia/commons/thumb/a/ab/{$id}.jpg/1280px-{$id}.jpg",
            'extmetadata' => ['LicenseShortName' => ['value' => $license], 'Artist' => ['value' => '<a href="#">Anónimo</a>']],
        ]],
    ];
    Http::fake([
        'commons.wikimedia.org/*' => Http::response(['query' => ['pages' => [
            '2' => $file(2, 'Miguel Hidalgo y Costilla.jpg', 'Public domain'),
            '1' => $file(1, 'Miguel Hidalgo retrato.png', 'CC0'),
            '3' => $file(3, 'Mosaico Miguel Hidalgo.jpg', 'CC BY-SA 4.0'),
            '4' => $file(4, 'Hidalgo signature.jpg', 'Public domain'),
            '5' => $file(5, 'Hidalgo chiquito.jpg', 'Public domain', 249, 300),
            '6' => $file(6, 'Av. Miguel Hidalgo, Ciudad de México.jpg', 'Public domain'),
        ]]]),
        'thumb.wikimedia.org/*' => Http::response(photoJpeg(120, 90, 60, 900, 1200)),
        'pixabay.com/api/*' => Http::response(['hits' => []]),
    ]);

    ($this->search)(['q' => 'imagen de Miguel Hidalgo'])
        ->assertOk()
        ->assertJsonPath('results.*.key', ['w1', 'w2'])
        ->assertJsonPath('results.0.thumb', 'https://thumb.wikimedia.org/wikipedia/commons/thumb/a/ab/1.jpg/500px-1.jpg')
        ->assertJsonPath('results.1.tags', 'Miguel Hidalgo y Costilla');
    Http::assertSent(fn (Request $request): bool => str_contains($request->url(), 'commons.wikimedia.org')
        && $request['gsrsearch'] === 'Miguel Hidalgo y Costilla filetype:bitmap' && $request->hasHeader('User-Agent', 'PrintShopImageSearch/1.0'));

    ($this->printImages)(['w2'], 'Miguel Hidalgo')->assertSessionHasNoErrors();
    expect(BankImage::sole())->source->toBe('wikimedia')->source_id->toBe('2')->author->toBe('Anónimo')
        ->and(Storage::disk('local')->exists('bank/wikimedia-2.jpg'))->toBeTrue();
    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://thumb.wikimedia.org/wikipedia/commons/thumb/a/ab/2.jpg/1280px-2.jpg');
});

it('knows which searches are portraits', function (string $search, ?string $query) {
    expect(ImageBank::portraitQuery($search, ImageBank::words($search)))->toBe($query);
})->with([
    ['Hidalgo', 'Miguel Hidalgo y Costilla'],
    ['imagen de Emiliano Zapata', 'Emiliano Zapata'],
    ['pancho villa', 'Pancho Villa'],
    ['la corregidora', 'Josefa Ortiz de Domínguez'],
    ['Sor Juana', 'Sor Juana Inés de la Cruz'],
    ['niños héroes', 'Niños Héroes'],
    ['retrato de Albert Einstein', 'Albert Einstein'],
    ['villa navideña', null],
    ['aparato digestivo', null],
]);

it('says so when it cannot search', function () {
    Http::fake(['pixabay.com/*' => Http::response(['error' => 'down'], 500)]);

    ($this->search)(['q' => 'volcán'])
        ->assertStatus(503)
        ->assertJsonPath('message', 'No se pudo buscar en este momento. Intenta otra vez en un rato.');
});

it('only prints images it found in a search', function () {
    fakePixabay();

    ($this->printImages)(['p999'])->assertSessionHasErrors(['files' => 'Esa imagen ya no está en la búsqueda. Vuelve a buscarla.']);

    expect(PrintJob::count())->toBe(0);
    Http::assertNothingSent();
});

it('shows the search only when there is somewhere to search', function () {
    $this->actingAs($this->operator)->get(route('operator.print-jobs.index'))->assertSee('Buscar imagen');

    config(['services.pixabay.key' => null]);
    $this->actingAs($this->operator)->get(route('operator.print-jobs.index'))->assertDontSee('Buscar imagen');
});

it('understands what is being searched', function (string $text, string $topic, array $words) {
    expect(ImageBank::topic($text))->toBe($topic)
        ->and(ImageBank::words($text))->toBe($words);
})->with([
    ['necesito una imagen del aparato digestivo', 'aparato digestivo', ['aparato', 'digestivo']],
    ['Imágenes de los Volcanes', 'Volcanes', ['volcan']],
    ['quiero imprimir una imagen', '', []],
]);

describe('school sheets', function () {
    beforeEach(function () {
        fakePixabay(12);
        $this->sheet = function (string $askedAs, array $more = []): BankImage {
            static $next = 0;

            return BankImage::create(['source' => 'own', 'source_id' => 'sheet-'.++$next, 'kind' => 'illustration', 'path' => 'bank/x.jpg', 'thumb_path' => 'bank/x-thumb.jpg', 'width' => 900, 'height' => 800,
                'tags' => 'lámina', 'keywords' => ' lamina ', 'asked_as' => $askedAs, ...$more]);
        };
        $this->keys = fn (string $query, array $more = []): array => ($this->search)(['q' => $query, ...$more])->assertOk()->json('results.*.key');
    });

    it('answers with the sheet alone, before what the search showed other times', function () {
        ImageSearch::create(['words' => ImageBank::searchKey(ImageBank::words('plato del buen comer')), 'type' => 'illustration', 'label' => 'x', 'edited_at' => now(),
            'bank_image_ids' => [BankImage::create(['source' => 'pixabay', 'source_id' => '1', 'kind' => 'photo', 'path' => 'a', 'thumb_path' => 'a', 'width' => 1, 'height' => 1, 'tags' => 'comida', 'keywords' => ' comida '])->id]]);
        $color = ($this->sheet)("plato del buen comer\nplato del bien comer", ['kind' => 'photo']);
        $toColor = ($this->sheet)('Plato del bien comer');

        expect(($this->keys)('necesito una imagen del PLATO del buen comer'))->toBe(["b{$color->id}"])
            ->and(($this->keys)('plato del bien comer'))->toBe(["b{$color->id}", "b{$toColor->id}"]);
    });

    it('brings the usual ones with "Buscar más"', function () {
        $sheet = ($this->sheet)('plato del bien comer');
        expect(($this->keys)('plato del bien comer', ['exclude' => ["b{$sheet->id}"]]))->toHaveCount(6)->not->toContain("b{$sheet->id}");
    });

    it('goes first, with the usual ones after it, when the search says something else', function () {
        $sheet = ($this->sheet)('mapa de México');
        $names = ($this->sheet)('mapa de México con nombres');
        expect(array_slice(($this->keys)('mapa de méxico con nombres y capitales'), 0, 2))->toBe(["b{$names->id}", "b{$sheet->id}"])
            ->and(($this->keys)('mapa de méxico con nombres y capitales'))->toHaveCount(6)
            ->and(($this->keys)('mapa de México'))->toBe(["b{$sheet->id}"])
            ->and(($this->keys)('mapa de Europa'))->not->toContain("b{$sheet->id}");
    });

    it('is left out when hidden, and works without Pixabay', function () {
        $sheet = ($this->sheet)('sistema solar');
        config(['services.pixabay.key' => null]);
        expect(($this->keys)('sistema solar'))->toBe(["b{$sheet->id}"])->and(app(ImageBank::class)->isSchoolSheet('el sistema solar'))->toBeTrue()
            ->and(app(ImageBank::class)->isSchoolSheet('mi sistema solar no sirve'))->toBeFalse();
        $sheet->update(['hidden_at' => now()]);
        expect(($this->keys)('sistema solar'))->toBe([])->and(app(ImageBank::class)->isSchoolSheet('sistema solar'))->toBeFalse();
    });
});
