<?php

use App\Enums\LogoAnimation;
use App\Enums\LogoRenderStatus;
use App\Exceptions\MediaRejected;
use App\Models\Business;
use App\Models\LogoOrder;
use App\Models\LogoRender;
use App\Services\Logos\LogoDesk;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/*
| Animated logos: a worker outside the project takes each one, makes the video and returns it.
*/

const LOGO_SVG = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 10 10"><rect width="10" height="10"/></svg>';

beforeEach(function () {
    Storage::fake('local');
    $this->freezeSecond();
    config([
        'logos.token_hash' => hash('sha256', 'secreto'),
        'services.telegram.token' => 'tg-token',
        'services.telegram.username' => 'avisos_bot',
    ]);
    Http::fake(['api.telegram.org/*' => Http::response(['ok' => true])]);
    $this->gabbana = Business::factory()->create(['subdomain' => 'gabbana', 'telegram_chat_ids' => ['111']]);
    $this->desk = app(LogoDesk::class);
    $this->withToken('secreto');
});

function openLogo(string $contents, string $name): LogoOrder
{
    $order = test()->desk->start(test()->gabbana, null);
    test()->desk->keepLogo($order, $contents, $name);

    return $order;
}

function logoRender(LogoAnimation $animation = LogoAnimation::Pieces): LogoRender
{
    return test()->desk->request(openLogo(LOGO_SVG, 'logo.svg'), $animation);
}

function putVideo(LogoRender $render, string $body = "\0\0\0\x18ftypisom-video")
{
    return test()->call('PUT', "/api/logos/{$render->id}/video", server: ['HTTP_AUTHORIZATION' => 'Bearer secreto', 'CONTENT_TYPE' => 'video/mp4', 'HTTP_ACCEPT' => 'application/json'], content: $body);
}

it('keeps everyone without the token out of every route', function () {
    $render = logoRender();
    $routes = [['POST', 'siguiente'], ['GET', "{$render->id}/logo"], ['PUT', "{$render->id}/video"], ['POST', "{$render->id}/estado"], ['POST', 'aviso']];

    foreach ($routes as [$method, $path]) {
        $this->withToken('otro')->json($method, "/api/logos/{$path}")->assertUnauthorized();
        $this->flushHeaders()->json($method, "/api/logos/{$path}")->assertUnauthorized();
    }
    config(['logos.token_hash' => null]);
    $this->withToken('secreto')->postJson('/api/logos/siguiente')->assertUnauthorized();
    expect($render->refresh()->status)->toBe(LogoRenderStatus::Queued);
});

it('goes from the queue to a finished video', function () {
    $this->postJson('/api/logos/siguiente')->assertNoContent();
    $render = logoRender();
    $this->travel(40)->seconds();

    $this->postJson('/api/logos/siguiente')->assertOk()
        ->assertExactJson(['id' => (string) $render->id, 'animacion' => 'piezas', 'tipo' => 'muestra', 'formatos' => ['cuadrado'], 'fondo' => null, 'espera' => 40]);
    $this->postJson('/api/logos/siguiente')->assertNoContent();
    expect($this->get("/api/logos/{$render->id}/logo")->assertOk()->getContent())->toBe(LOGO_SVG);

    putVideo($render)->assertNoContent();
    $first = $render->refresh()->video_path;
    putVideo($render, "\0\0\0\x18ftypisom-otro")->assertNoContent();
    Storage::disk('local')->assertMissing($first);
    expect(Storage::disk('local')->get($render->refresh()->video_path))->toEndWith('otro');

    $this->postJson("/api/logos/{$render->id}/estado", ['estado' => 'listo', 'avisos' => []])->assertNoContent();
    expect($render->refresh()->status)->toBe(LogoRenderStatus::Done)->and($render->finished_at)->not->toBeNull();
    Http::assertNothingSent();
});

it('ignores whatever is repeated once it is closed', function () {
    $render = logoRender();
    $this->postJson('/api/logos/siguiente')->assertOk();
    $this->postJson("/api/logos/{$render->id}/estado", ['estado' => 'revisar', 'avisos' => ['Muy pequeño.']])->assertNoContent();
    $this->postJson("/api/logos/{$render->id}/estado", ['estado' => 'listo'])->assertNoContent();

    expect($render->refresh()->status)->toBe(LogoRenderStatus::Review)->and($render->message)->toBe('Muy pequeño.');
    putVideo($render)->assertConflict();
    $this->getJson("/api/logos/{$render->id}/logo")->assertConflict();
    Http::assertSentCount(1);
    Http::assertSent(fn (Request $request) => str_contains($request['text'], 'Muy pequeño.') && $request['chat_id'] === '111');
});

it('offers a lost one again and gives it to a person after three tries', function () {
    $render = logoRender();
    foreach ([1, 2, 3] as $attempt) {
        $this->postJson('/api/logos/siguiente')->assertOk()->assertJsonPath('id', (string) $render->id);
        expect($render->refresh()->attempts)->toBe($attempt);
        $this->travel(9)->minutes();
        $this->postJson('/api/logos/siguiente')->assertNoContent();
        $this->travel(1)->minutes();
    }
    $next = logoRender();
    $this->postJson('/api/logos/siguiente')->assertOk()->assertJsonPath('id', (string) $next->id);

    expect($render->refresh()->status)->toBe(LogoRenderStatus::Review)->and($render->message)->toContain('3 intentos');
    Http::assertSentCount(1);
});

it('makes the clean video only for a paid order', function () {
    $render = logoRender();
    expect(fn () => $this->desk->request($render->order, LogoAnimation::Pieces, final: true))->toThrow(InvalidArgumentException::class);
    // Not even when the render says so.
    $render->update(['is_final' => true]);
    $this->postJson('/api/logos/siguiente')->assertJsonPath('tipo', 'muestra');

    $render->order->update(['paid_at' => now()]);
    $this->desk->request($render->order, LogoAnimation::Shine, final: true, background: '#ffffff');
    $this->postJson('/api/logos/siguiente')->assertJsonPath('tipo', 'final')->assertJsonPath('formatos', ['cuadrado', 'vertical'])->assertJsonPath('fondo', '#ffffff');
});

it('does not take a report without its video as done', function () {
    $render = logoRender();
    $this->postJson('/api/logos/siguiente')->assertOk();
    putVideo($render, 'esto no es un video')->assertUnprocessable();
    $this->postJson("/api/logos/{$render->id}/estado", ['estado' => 'cualquiera'])->assertUnprocessable();
    $this->postJson("/api/logos/{$render->id}/estado", ['estado' => 'listo'])->assertNoContent();

    expect($render->refresh()->status)->toBe(LogoRenderStatus::Review)->and($render->message)->toContain('no llegó el video');
});

it('keeps the reason when the logo is no good', function () {
    $render = logoRender();
    $this->postJson('/api/logos/siguiente')->assertOk();
    $this->postJson("/api/logos/{$render->id}/estado", ['estado' => 'error', 'mensaje' => 'La imagen es muy pequeña.'])->assertNoContent();

    expect($render->refresh()->status)->toBe(LogoRenderStatus::Failed)->and($render->message)->toBe('La imagen es muy pequeña.');
    Http::assertNothingSent();
});

it('passes the worker\'s notice to the owner, or says nobody got it', function () {
    $this->postJson('/api/logos/aviso', ['texto' => 'Considera un servidor propio.'])->assertNoContent();
    Http::assertSent(fn (Request $request) => $request['text'] === 'Considera un servidor propio.');

    $this->gabbana->update(['telegram_chat_ids' => null]);
    $this->postJson('/api/logos/aviso', ['texto' => 'Otra vez.'])->assertServiceUnavailable();
});

it('does not count the worker\'s polling against its notices', function () {
    foreach (range(1, 30) as $ignored) {
        $this->postJson('/api/logos/siguiente')->assertNoContent();
    }
    $this->postJson('/api/logos/aviso', ['texto' => 'Aviso.'])->assertNoContent();
});

it('tells logos by what they are, not by their name', function (string $contents, ?string $mime) {
    if ($mime === null) {
        expect(fn () => openLogo($contents, 'logo.png'))->toThrow(MediaRejected::class);
        Storage::disk('local')->assertDirectoryEmpty('logos');
        expect(LogoOrder::sole()->logo_path)->toBeNull();

        return;
    }
    $order = openLogo($contents, '../../x\\logo.exe');
    expect($order->logo_mime)->toBe($mime)->and($order->logo_name)->toBe('logo.exe')->and($order->logo_path)->not->toContain('exe');
    Storage::disk('local')->assertExists($order->logo_path);
})->with([
    'svg' => [LOGO_SVG, 'image/svg+xml'],
    'svg with a header' => ["<?xml version=\"1.0\"?>\n<!-- Creado en Illustrator -->\n<!DOCTYPE svg>\n".LOGO_SVG, 'image/svg+xml'],
    'png' => [base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='), 'image/png'],
    'web page' => ['<!DOCTYPE html><html><body>hola</body></html>', null],
    'text' => ['hola', null],
    'empty' => ['', null],
    'too big' => [str_repeat('a', LogoDesk::MAX_LOGO_BYTES + 1), null],
]);

it('only draws the outline of an SVG', function () {
    $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
    $order = openLogo($png, 'logo.png');

    expect(fn () => $this->desk->request($order, LogoAnimation::Draw))->toThrow(InvalidArgumentException::class);
    expect(logoRender(LogoAnimation::Draw)->status)->toBe(LogoRenderStatus::Queued);
});

it('deletes the files after the shop\'s retention, but not while one is being made', function () {
    $this->gabbana->update(['file_retention_days' => 7]);
    $done = logoRender();
    $this->postJson('/api/logos/siguiente');
    putVideo($done);
    $this->postJson("/api/logos/{$done->id}/estado", ['estado' => 'listo']);
    $waiting = logoRender();

    $this->travel(6)->days();
    $this->artisan('files:purge')->assertSuccessful();
    Storage::disk('local')->assertExists($done->refresh()->video_path);

    $this->travel(1)->days();
    $this->artisan('files:purge')->assertSuccessful();
    Storage::disk('local')->assertMissing($done->video_path);
    Storage::disk('local')->assertMissing($done->order->logo_path);
    Storage::disk('local')->assertExists($waiting->order->logo_path);
    expect($done->order->refresh()->files_deleted_at)->not->toBeNull();
});

it('gives a token whose hash opens the routes', function () {
    Artisan::call('logo:token');
    $output = Artisan::output();
    preg_match('/LOGOS_TOKEN_HASH=(\w{64})/', $output, $hash);
    preg_match('/LOGOS_TOKEN=(lg_\w{48})/', $output, $token);

    config(['logos.token_hash' => $hash[1]]);
    $this->withToken($token[1])->postJson('/api/logos/siguiente')->assertNoContent();
});

it('queues a local file from the console', function () {
    $file = tempnam(sys_get_temp_dir(), 'logo');
    file_put_contents($file, LOGO_SVG);

    $this->artisan('logo:create-test', ['file' => $file, '--animation' => 'trazo', '--final' => true])->assertSuccessful();
    $this->postJson('/api/logos/siguiente')->assertJsonPath('animacion', 'trazo')->assertJsonPath('tipo', 'final');
    $this->artisan('logo:create-test', ['file' => $file, '--animation' => 'otra'])->assertFailed();
    unlink($file);
});
