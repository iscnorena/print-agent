<?php

use App\Jobs\ProcessIncomingWhatsAppMessage;
use App\Models\BetaTester;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\LogoOrder;
use App\Models\Translation;
use App\Models\WhatsAppMessage;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
| The bot's extras while they are being tested: only the phones on the shop's list get them,
| and for everybody else they do not exist.
*/

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();
    config(['whatsapp.token' => 'token', 'whatsapp.base_url' => 'https://graph.facebook.com', 'whatsapp.collect_seconds' => 0, 'services.telegram.token' => null]);
    Http::fake(['*' => fn () => Http::response(['id' => 'm', 'messages' => [['id' => 'wamid.'.fake()->uuid()]]])]);
    $this->gabbana = Business::factory()->create([
        'name' => 'Papelería Gabbana', 'subdomain' => 'gabbana', 'whatsapp_phone_number_id' => '100200300',
        'offers_translation' => true, 'offers_logo' => true, 'beta_modules' => array_keys(Business::MODULES),
    ]);
    Location::factory()->create(['business_id' => $this->gabbana->id]);
});

/**
 * What the bot answers to a text or to a button, as the JSON it sends.
 */
function betaReply(string $input, string $phone = '7441234567'): string
{
    $before = Http::recorded()->count();
    $record = WhatsAppMessage::create([
        'business_id' => test()->gabbana->id, 'wa_message_id' => 'wamid.'.fake()->uuid(), 'direction' => 'in', 'type' => 'text', 'status' => 'received',
        'payload' => ['message' => ['from' => "521{$phone}", 'type' => 'text', 'text' => ['body' => $input]], 'contact' => ['profile' => ['name' => 'Ana']]],
    ]);
    app()->call([new ProcessIncomingWhatsAppMessage($record->id), 'handle']);

    return Http::recorded()->slice($before)
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => isset($request['type']))
        ->map(fn (Request $request): string => json_encode($request->data(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES))
        ->implode("\n");
}

it('answers who is not on the list as if the modules were off', function (string $text) {
    $testing = betaReply($text, '7441110000');
    $this->gabbana->update(['disabled_activities' => array_keys(Business::ACTIVITIES), 'offers_translation' => false, 'offers_logo' => false, 'beta_modules' => []]);
    $off = betaReply($text, '7441110001');

    expect($testing)->not->toBe('')->not->toContain('prueba')
        ->and(str_replace('7441110000', '7441110001', $testing))->toBe($off)
        ->and(Translation::count() + LogoOrder::count())->toBe(0);
})->with(['Hola', 'Quiero traducir un manual', 'Quiero animar mi logo', 'sopa de letras de animales', 'crucigrama de planetas', 'lista de rifa', 'monografía de Benito Juárez', 'activities', 'act:translation', 'act:raffle']);

it('offers them to a beta tester, marked as a test in the menu', function () {
    $this->gabbana->betaTesters()->create(['name' => 'Ana', 'phone' => '7441234567']);
    $this->gabbana->update(['beta_modules' => [Business::MODULE_TRANSLATION, Business::MODULE_LOGO]]);

    expect(betaReply('Hola'))->toContain('traduzco documentos')->toContain('animo tu logo');
    expect(betaReply('activities'))
        ->toContain('{"id":"act:translation","title":"Traducir al español","description":"(prueba)"}')
        ->toContain('{"id":"act:logo","title":"Animar mi logo","description":"(prueba)"}')
        ->toContain('{"id":"act:raffle","title":"Lista de rifa"}');

    betaReply('Quiero traducir un manual');
    expect(Translation::count())->toBe(1);
});

it('stops offering them to who leaves the list, and opens them to everybody without the mark', function () {
    $tester = $this->gabbana->betaTesters()->create(['name' => 'Ana', 'phone' => '7441234567']);
    expect(betaReply('activities'))->toContain('act:logo');
    $tester->delete();
    expect(betaReply('act:logo'))->toContain('ya no está disponible');

    $this->gabbana->update(['beta_modules' => []]);
    expect(betaReply('activities', '7441110000'))->toContain('act:logo')->not->toContain('(prueba)');
});

it('goes on with a translation already accepted when its module closes', function () {
    $this->gabbana->betaTesters()->create(['name' => 'Ana', 'phone' => '7441234567']);
    betaReply('Quiero traducir un manual');
    Translation::sole()->update(['status' => 'in_progress', 'folio' => 'T1-4567', 'paid_at' => now(), 'due_at' => now()->addDay()]);
    BetaTester::query()->delete();
    $this->gabbana->update(['offers_translation' => false]);

    expect(betaReply('¿Ya está mi traducción?'))->toContain('sigue en proceso');
});

it('counts both lists at a shop another shop\'s bot serves, and both levels where that shop does the work', function () {
    $shop = Business::factory()->create(['name' => 'La Gabbana', 'subdomain' => 'prueba', 'host_business_id' => $this->gabbana->id, 'offers_translation' => true]);
    $ana = Customer::factory()->create(['business_id' => $this->gabbana->id, 'phone' => '7441234567']);
    $luis = Customer::factory()->create(['business_id' => $this->gabbana->id, 'phone' => '7441110000']);
    $shop->betaTesters()->create(['name' => 'Ana', 'phone' => $ana->phone]);

    // Its own level says everybody, but Gabbana, who translates, is still testing.
    expect($shop->offersTo(Business::MODULE_TRANSLATION, $ana))->toBeTrue()
        ->and($shop->offersTo(Business::MODULE_TRANSLATION, $luis))->toBeFalse()
        ->and($shop->offersTo(Business::ACTIVITY_RAFFLE, $luis))->toBeTrue()
        ->and($this->gabbana->offersTo(Business::MODULE_TRANSLATION, $ana))->toBeFalse();

    $this->gabbana->betaTesters()->create(['name' => 'Luis', 'phone' => $luis->phone]);
    expect($shop->offersTo(Business::MODULE_TRANSLATION, $luis))->toBeTrue();

    $this->gabbana->update(['offers_translation' => false]);
    expect($shop->fresh()->offersTo(Business::MODULE_TRANSLATION, $ana))->toBeFalse();
});
