<?php

use App\Models\SavedTopic;
use App\Services\Topics\TopicBank;
use App\Services\Topics\WikipediaUnavailable;
use Illuminate\Http\Client\Factory;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

beforeEach(function () {
    Storage::fake(config('printing.disk'));
    Sleep::fake();
});

/**
 * Forget the fakes so far and have every site answer "too many requests".
 */
function everythingIsBusy(): void
{
    Cache::flush();
    Http::swap(new Factory);
    Http::fake(['*' => Http::response('busy', 429)]);
}

it('keeps the article with its picture and does not ask again', function () {
    fakeWikipedia();
    app(TopicBank::class)->find('Benito Juárez');
    everythingIsBusy();

    $topic = app(TopicBank::class)->find('benito juarez');

    expect($topic->article()->title)->toBe('Benito Juárez')
        ->and($topic->article()->blocks)->toHaveCount(3)
        ->and($topic->article()->imageCredit)->toBe('Pelegrín Clavé, dominio público')
        ->and($topic->picture())->not->toBeEmpty();
    Http::assertNothingSent();
});

it('uses the saved one when it is time to update and Wikipedia does not answer', function () {
    fakeWikipedia();
    app(TopicBank::class)->find('Benito Juárez');
    everythingIsBusy();
    $this->travel(4)->months();

    expect(app(TopicBank::class)->find('Benito Juárez')->title)->toBe('Benito Juárez');
    expect(fn () => app(TopicBank::class)->find('Frida Kahlo'))->toThrow(WikipediaUnavailable::class);
});

it('tries again the picture it could not download', function () {
    Http::fake(['upload.wikimedia.org/*' => Http::sequence()->push('busy', 429)->push('busy', 429)->push('busy', 429)->whenEmpty(Http::response('picture'))]);
    fakeWikipedia();

    $topic = app(TopicBank::class)->find('Benito Juárez');
    expect($topic->picture())->toBeNull()
        ->and($topic->article()->credits())->not->toContain('Imagen:');

    expect(app(TopicBank::class)->find('Benito Juárez')->picture())->toBe('picture');
});

it('saves the school figures and skips the ones it has', function () {
    fakeWikipedia();

    $this->artisan('topics:preload')->expectsOutputToContain('All saved.')->assertSuccessful();
    expect(SavedTopic::sole()->title)->toBe('Benito Juárez');

    everythingIsBusy();
    $this->artisan('topics:preload')->expectsOutputToContain('All saved.')->assertSuccessful();
    Http::assertNothingSent();
});
