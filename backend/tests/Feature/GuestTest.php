<?php

use App\Jobs\ProcessIncomingWhatsAppMessage;
use App\Models\Business;
use App\Models\Cashier;
use App\Models\Customer;
use App\Models\Guest;
use App\Models\Location;
use App\Models\Order;
use App\Models\QrArrival;
use App\Models\Translation;
use App\Models\User;
use App\Models\WhatsAppMessage;
use App\Services\Bot\GuestDoor;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;

/*
| A bot only for guests: the counter registers a phone and gives its owner a code,
| which unlocks the bot from that phone.
*/

beforeEach(function () {
    Storage::fake('local');
    Queue::fake();
    config(['whatsapp.token' => 'token', 'whatsapp.base_url' => 'https://graph.facebook.com', 'whatsapp.collect_seconds' => 0, 'services.telegram.token' => null]);
    Http::fake(['*' => fn () => Http::response(['id' => 'm', 'messages' => [['id' => 'wamid.'.fake()->uuid()]]])]);
    $this->gabbana = Business::factory()->create(['name' => 'Papelería Gabbana', 'subdomain' => 'gabbana', 'whatsapp_phone_number_id' => '100200300', 'bot_whatsapp' => '7411370495', 'guests_only' => true]);
    Location::factory()->create(['business_id' => $this->gabbana->id]);
});

/**
 * What the bot answers to a message, joined. Phones come as WhatsApp sends them.
 *
 * @param  array<string, mixed>|string  $message
 */
function guestWrites(array|string $message, string $from = '5217441234567'): string
{
    $before = Http::recorded()->count();
    $record = WhatsAppMessage::create([
        'business_id' => test()->gabbana->id, 'wa_message_id' => 'wamid.'.fake()->uuid(), 'direction' => 'in', 'type' => 'text', 'status' => 'received',
        'payload' => ['message' => ['from' => $from, ...(is_string($message) ? ['type' => 'text', 'text' => ['body' => $message]] : $message)], 'contact' => ['profile' => ['name' => 'Ana']]],
    ]);
    app()->call([new ProcessIncomingWhatsAppMessage($record->id), 'handle']);
    expect($record->fresh()->status)->toBe('processed');

    return Http::recorded()->slice($before)->map(fn (array $pair): Request => $pair[0])->filter(fn (Request $request): bool => isset($request['type']))
        ->map(fn (Request $request): string => $request['text']['body'] ?? $request['interactive']['body']['text'] ?? '')->implode("\n---\n");
}

function guest(array $attributes = [], ?Business $shop = null): Guest
{
    $shop ??= test()->gabbana;

    return $shop->guests()->create(['name' => 'Ana', 'country' => '52', 'phone' => '7441234567', 'code' => 'GABBANA-7K4P', 'code_expires_at' => now()->addDays(30), ...$attributes]);
}

it('makes codes that are easy to read out, with the shop\'s own word', function (string $name, string $word) {
    $shop = Business::factory()->make(['name' => $name]);
    foreach (range(1, 40) as $ignored) {
        $code = Guest::newCode($shop)['code'];
        expect($code)->toMatch('/^'.$word.'-[A-HJKMNP-Z2-9]{4}$/')->and(Guest::looksLikeCode($code))->toBeTrue()->and(Guest::looksLikeCode(substr($code, -4)))->toBeTrue();
    }
})->with([['Papelería Gabbana', 'GABBANA'], ['La Gabbana', 'GABBANA'], ['Papelería', 'CLUB'], ['Papelería El Ángel', 'ANGEL']]);

it('asks for the code, and unlocks the bot once with a welcome', function (string $typed) {
    $guest = guest();
    expect(guestWrites('Hola'))->toBe(GuestDoor::ASK)
        ->and(guestWrites('sopa de letras de animales'))->toBe(GuestDoor::ASK);

    expect(guestWrites($typed))->toContain('¡Acceso desbloqueado, Ana!')->toContain('invitados de *Papelería Gabbana*')->toContain('Hola, soy el asistente de Papelería Gabbana');
    expect($guest->fresh()->activated_at)->not->toBeNull()
        ->and(guestWrites('Hola'))->toStartWith('Hola, soy el asistente')
        ->and(guestWrites('GABBANA-7K4P'))->toStartWith('Hola, soy el asistente');
})->with(['GABBANA-7K4P', 'gabbana 7k4p', 'gabbana7k4p', 'Hola, mi código es: Gabbana-7k4p.', '7k4p']);

it('does not take files nor let in another phone with someone else\'s code', function () {
    guest();
    expect(guestWrites(['type' => 'image', 'image' => ['id' => 'm-1']], '5217449998877'))->toBe(GuestDoor::ASK)
        ->and(guestWrites(['type' => 'image', 'image' => ['id' => 'm-2']], '5217449998877'))->toBe('')
        ->and(guestWrites('GABBANA-7K4P', '5217449998877'))->toBe(GuestDoor::WRONG)
        ->and(Order::count())->toBe(0);
});

it('stops who tries many codes for an hour, even with the right one', function () {
    guest();
    foreach (range(1, 4) as $try) {
        expect(guestWrites("GABBANA-2AB{$try}"))->toBe(GuestDoor::WRONG);
    }
    expect(guestWrites('GABBANA-2AB9'))->toBe(GuestDoor::WAIT)->and(guestWrites('GABBANA-7K4P'))->toBe(GuestDoor::WAIT);

    $this->travel(61)->minutes();
    expect(guestWrites('GABBANA-7K4P'))->toContain('desbloqueado');
});

it('does not take an expired code, but who is in stays in', function () {
    $guest = guest(['code_expires_at' => now()->subDay()]);
    expect(guestWrites('GABBANA-7K4P'))->toBe(GuestDoor::EXPIRED);
    $guest->update(['activated_at' => now()->subYear()]);
    expect(guestWrites('Hola'))->toStartWith('Hola, soy el asistente');

    $guest->delete();
    expect(guestWrites('Hola'))->toBe(GuestDoor::ASK);
});

it('tells a phone of the United States from the same digits in Mexico', function () {
    guest(['country' => '1', 'phone' => '7441234567']);
    expect(guestWrites('GABBANA-7K4P'))->toBe(GuestDoor::WRONG)
        ->and(guestWrites('GABBANA-7K4P', '17441234567'))->toContain('desbloqueado')
        ->and(guestWrites('Hola', '17441234567'))->toStartWith('Hola, soy el asistente');
    Http::assertSent(fn (Request $request): bool => ($request['to'] ?? null) === '17441234567');
});

it('is not asked for of the cashiers nor of who has something going, and QR scans still count', function () {
    Cashier::create(['business_id' => $this->gabbana->id, 'name' => 'Sahori', 'phone' => '7441112233']);
    expect(guestWrites('hola', '5217441112233'))->toContain('abrir caja 250');

    $ana = Customer::factory()->create(['business_id' => $this->gabbana->id, 'phone' => '7441234567']);
    $translation = Translation::create(['business_id' => $this->gabbana->id, 'provider_id' => $this->gabbana->id, 'customer_id' => $ana->id, 'status' => 'in_progress', 'folio' => 'T1-4567', 'page_price' => 1, 'pages' => 1, 'total' => 1, 'due_at' => now()->addDay()]);
    expect(guestWrites('¿Ya está mi traducción?'))->toContain('sigue en proceso');
    $translation->update(['status' => 'delivered']);
    expect(guestWrites('Hola, vi su código en una sopa de letras'))->toBe(GuestDoor::ASK)->and(QrArrival::count())->toBe(1);
});

it('leaves an open bot as it was, and its codes work too', function () {
    $this->gabbana->update(['guests_only' => false]);
    $guest = guest();
    expect(guestWrites('Hola'))->toStartWith('Hola, soy el asistente')
        ->and(guestWrites('GABBANA-7K4P', '5217449998877'))->not->toContain('código no es')
        ->and(guestWrites('GABBANA-7K4P'))->toContain('desbloqueado')
        ->and($guest->fresh()->activated_at)->not->toBeNull();
});

it('takes the guests of a shop it serves to pick up there, without asking', function () {
    $shop = Business::factory()->create(['name' => 'La Gabbana', 'subdomain' => 'prueba', 'host_business_id' => $this->gabbana->id]);
    guest([], $shop);
    expect(guestWrites('Hola'))->toBe(GuestDoor::ASK)
        ->and(guestWrites('Hola, voy a recoger en La Gabbana (código de papelería: prueba)'))->toBe(GuestDoor::ASK);
    expect(guestWrites('GABBANA-7K4P'))->toContain('invitados de *La Gabbana*')->toContain('recoger en *La Gabbana*')->not->toContain('en qué papelería');
    expect(Customer::sole()->shopFor($this->gabbana)->id)->toBe($shop->id);
});

it('registers guests at the counter and gives them their code and card', function () {
    $operator = User::factory()->create(['business_id' => $this->gabbana->id]);
    onBusiness($this->gabbana);
    $this->actingAs($operator)->get(route('operator.print-jobs.guests'))->assertOk()->assertSee('Todavía no hay nadie')->assertDontSee('abierto a todos');

    $this->post(route('operator.print-jobs.guests.store'), ['name' => 'Ana López', 'country' => '52', 'phone' => '+52 1 744 123 4567'])->assertRedirect(route('operator.print-jobs.guests'));
    $guest = Guest::sole();
    expect($guest)->phone->toBe('7441234567')->country->toBe('52');
    $this->get(route('operator.print-jobs.guests'))->assertSee('El código de')->assertSee($guest->code)->assertSee('741 137 0495');
    $this->get(route('operator.print-jobs.guests.card', $guest))->assertOk()->assertSee($guest->code)->assertSee('Ana López')->assertSee('data:image/svg+xml;base64', false);

    $this->post(route('operator.print-jobs.guests.store'), ['name' => 'Otra', 'country' => '52', 'phone' => '7441234567'])->assertSessionHasErrors('phone');
    $this->post(route('operator.print-jobs.guests.store'), ['name' => 'Joe', 'country' => '1', 'phone' => '(210) 555-0100'])->assertSessionHasNoErrors();
    $this->post(route('operator.print-jobs.guests.store'), ['name' => 'Joe', 'country' => '44', 'phone' => '2105550101'])->assertSessionHasErrors('country');
    $this->post(route('operator.print-jobs.guests.store'), ['name' => '', 'country' => '1', 'phone' => '52 744 123 4567'])->assertSessionHasErrors(['name', 'phone']);
    expect(Guest::count())->toBe(2);

    $before = $guest->code;
    $this->post(route('operator.print-jobs.guests.renew', $guest))->assertRedirect();
    expect($guest->fresh()->code)->not->toBe($before);
    $this->get(route('operator.print-jobs.guests'));
    $this->get(route('operator.print-jobs.guests', ['q' => '210 555']))->assertSee('Joe')->assertDontSee('Ana López');

    $guest->update(['activated_at' => now()]);
    $this->post(route('operator.print-jobs.guests.renew', $guest))->assertConflict();
    $this->get(route('operator.print-jobs.guests.card', $guest))->assertNotFound();
    $this->delete(route('operator.print-jobs.guests.destroy', $guest))->assertRedirect();
    expect(Guest::count())->toBe(1);
});

it('keeps each shop\'s guests to itself', function () {
    $other = Business::factory()->create(['subdomain' => 'lupita']);
    $guest = guest();
    onBusiness($other);
    $this->actingAs(User::factory()->create(['business_id' => $other->id]));
    $this->get(route('operator.print-jobs.guests.card', $guest))->assertNotFound();
    $this->post(route('operator.print-jobs.guests.renew', $guest))->assertNotFound();
    $this->delete(route('operator.print-jobs.guests.destroy', $guest))->assertNotFound();
    expect(Guest::count())->toBe(1);
});

it('is turned on and off from the platform\'s panel', function () {
    onPlatform();
    $put = fn (array $fields) => $this->actingAs(User::factory()->superadmin()->create())->put(route('admin.businesses.update', $this->gabbana), [
        'name' => 'Papelería Gabbana', 'subdomain' => 'gabbana', 'primary_color' => '#C8157A', 'is_active' => '1', 'whatsapp_phone_number_id' => '100200300', ...$fields,
    ])->assertSessionHasNoErrors();
    $put(['bot_access' => 'all']);
    expect($this->gabbana->fresh()->guests_only)->toBeFalse();
    $put(['bot_access' => 'guests']);
    $put([]);
    expect($this->gabbana->fresh()->guests_only)->toBeTrue();
});

it('asks for the code with the bot\'s own name when it has one', function () {
    $this->gabbana->update(['bot_name' => 'Gabbana Bot']);
    expect(guestWrites('Hola'))->toStartWith('Hola 👋 Soy Gabbana Bot, un asistente solo para invitados.')->toContain('Escribe tu código');
});
