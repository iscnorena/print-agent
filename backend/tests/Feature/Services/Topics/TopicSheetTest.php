<?php

use App\Services\Bot\TopicConversation;
use App\Services\Topics\TopicArticle;
use App\Services\Topics\TopicSheet;
use App\Services\Topics\WikipediaClient;
use App\Services\Topics\WikipediaUnavailable;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;

it('finds the article, not the list of meanings, with its text and picture credit', function () {
    fakeWikipedia();

    $article = app(WikipediaClient::class)->article('Benito Juárez');

    expect($article->title)->toBe('Benito Juárez')
        ->and($article->blocks)->toBe([
            ['p', 'Benito Pablo Juárez García fue un abogado y político mexicano de origen zapoteca. Fue presidente de México.'],
            ['h2', 'Primeros años'],
            ['p', 'Nació el 21 de marzo de 1806 en San Pablo Guelatao, Oaxaca, en una familia zapoteca.'],
        ])
        ->and($article->imageCredit)->toBe('Pelegrín Clavé, dominio público')
        ->and($article->credits())->toBe('Texto: «Benito Juárez», Wikipedia en español, licencia CC BY-SA 4.0 (https://es.wikipedia.org/wiki/Benito_Juárez). Imagen: Pelegrín Clavé, dominio público, vía Wikimedia Commons.');

    Http::assertSent(fn (Request $request): bool => ($request['titles'] ?? null) === 'Benito Juárez' && $request->hasHeader('User-Agent', 'PrintShopImageSearch/1.0'));
});

it('says when nothing was found', function () {
    fakeWikipedia(found: false);

    expect(app(WikipediaClient::class)->article('xyzzy'))->toBeNull();
});

it('does not take a busy answer as a topic that does not exist', function (array $answer) {
    Sleep::fake();
    Http::fake(['es.wikipedia.org/*' => Http::response($answer)]);

    expect(fn () => app(WikipediaClient::class)->article('Emiliano Zapata'))->toThrow(WikipediaUnavailable::class);
})->with([
    'an error inside a 200' => [['error' => ['code' => 'cirrussearch-too-busy-error']]],
    'an article without its text' => [['query' => ['pages' => [['title' => 'Emiliano Zapata', 'index' => 1]]]]],
]);

it('remembers articles for a day', function () {
    fakeWikipedia();

    app(WikipediaClient::class)->article('Benito Juárez');
    app(WikipediaClient::class)->article('benito juárez');

    Http::assertSentCount(3); // Search, page and credit, once.
});

it('fits any article on one letter sheet, ending on a full sentence', function () {
    $sentence = 'Esta es una oración de prueba con varias palabras para llenar la hoja carta completa.';
    $article = new TopicArticle('Tema largo', 'https://es.wikipedia.org/wiki/Tema', [
        ['p', str_repeat("{$sentence} ", 30)],
        ['h2', 'Otra parte'],
        ['p', str_repeat("{$sentence} ", 40)],
    ]);
    $canvas = imagecreatetruecolor(400, 300);
    ob_start();
    imagepng($canvas);

    $pdf = app(TopicSheet::class)->render($article, (string) ob_get_clean());

    expect($pdf)->toStartWith('%PDF')
        ->and(preg_match_all('#/Type /Page\b(?!s)#', $pdf))->toBe(1);
});

it('splits text into sentences', function () {
    expect(TopicSheet::sentences('Nació en 1806. Fue presidente. ¿Por qué? «Respeto».'))
        ->toBe(['Nació en 1806.', 'Fue presidente.', '¿Por qué?', '«Respeto».']);
});

it('knows when someone asks for a monograph', function (string $text, ?string $topic) {
    expect(TopicConversation::asksForTopic($text))->toBe($topic);
})->with([
    ['Monografía de Benito Juárez', 'Benito Juárez'],
    ['quiero una biografia de Miguel Hidalgo', 'Miguel Hidalgo'],
    ['Información sobre los volcanes', 'volcanes'],
    ['Me imprime una monografía con imágenes del sistema solar?', 'sistema solar'],
    ['Hoja con texto de la Revolución mexicana', 'Revolución mexicana'],
    ['Monografía Benito Juárez', 'Benito Juárez'],
    ['biografia Miguel Hidalgo', 'Miguel Hidalgo'],
    ['monografía para mañana', null],
    ['imagen del sistema solar', null],
    ['Quiero imprimir', null],
    ['¿Me das información?', null],
]);
