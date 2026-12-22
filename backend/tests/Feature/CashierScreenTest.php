<?php

use App\Enums\CashierMenu;
use App\Enums\UserRole;
use App\Models\Business;
use App\Models\Guest;
use App\Models\Location;
use App\Models\User;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Route;
use Illuminate\Testing\TestResponse;

/*
| The cashiers' screen: an account that only opens the menus turned on for it
| from the counter. It starts with Mostrador and Caja. She
| logs in with a 4-digit PIN: 1234 the first time, then one of her own.
*/

beforeEach(function () {
    $this->shop = onBusiness(Business::factory()->create(['name' => 'La Gabbana', 'subdomain' => 'gabbana', 'whatsapp_phone_number_id' => '100200300', 'bot_whatsapp' => '7411370495']));
    Location::factory()->create(['business_id' => $this->shop->id]);
    $this->operator = User::factory()->create(['business_id' => $this->shop->id]);
    $this->cashier = User::factory()->create(['business_id' => $this->shop->id, 'role' => UserRole::Cashier]);
});

it('starts a cashier with the counter and the cash, without the shop\'s settings', function () {
    $this->actingAs($this->cashier)->get(route('operator.print-jobs.index'))->assertOk()
        ->assertSee('Por imprimir')->assertSee('>Mostrador</a>', false)->assertSee('>Caja</a>', false)
        ->assertDontSee('>Invitados</a>', false)->assertDontSee('>PDF</a>', false)->assertDontSee('>Reportes</a>', false)
        ->assertDontSee('Pantalla de cajera')->assertDontSee('Avisos en tu celular')->assertDontSee('Cerrar hoy')->assertDontSee('Cartel de WhatsApp');
    $this->get(route('operator.pdf-tools.index'))->assertRedirect(route('operator.print-jobs.index'));
    $this->get(route('operator.print-jobs.guests'))->assertRedirect(route('operator.print-jobs.index'));

    $this->actingAs($this->operator)->get(route('operator.print-jobs.index'))->assertOk()
        ->assertSee('Pantalla de cajera')->assertSee('Avisos en tu celular')->assertSee('>Caja</a>', false);
});

it('opens each menu once it is turned on', function (string $menu) {
    $this->shop->update(['offers_translation' => true, 'offers_logo' => true, 'cashier_menus' => [$menu]]);
    $case = CashierMenu::from($menu);
    $this->actingAs($this->cashier)->get(route($case->route()))->assertOk()->assertSee('>'.$case->label().'</a>', false);
    foreach (CashierMenu::cases() as $other) {
        if ($other !== $case) {
            $this->get(route($other->route()))->assertRedirect(route($case->route()));
        }
    }
})->with(array_column(CashierMenu::cases(), 'value'));

it('locks the switch of what the shop does not offer and keeps it as it was', function () {
    $this->shop->update(['offers_translation' => false, 'offers_logo' => false, 'cashier_menus' => ['counter', 'translations']]);
    $this->actingAs($this->operator)->get(route('operator.print-jobs.index'))->assertSee('Tu papelería no lo tiene activo');
    $this->put(route('operator.print-jobs.cashier-screen.menus'), ['menus' => ['pdf', 'logos']])->assertSessionHasNoErrors();
    expect($this->shop->fresh()->cashier_menus)->toBe(['pdf', 'translations']);
    $this->put(route('operator.print-jobs.cashier-screen.menus'), ['menus' => []])->assertSessionHasErrorsIn('cashierMenus', ['menus']);

    $this->shop->update(['cashier_menus' => ['translations']]);
    $this->actingAs($this->cashier)->get(route('operator.print-jobs.index'))->assertOk();
    $this->get(route('operator.print-jobs.translations'))->assertRedirect(route('operator.print-jobs.index'));
});

it('shows a cashier the cash without who may write to the bot', function () {
    $this->shop->update(['cashier_menus' => ['cash']]);
    $this->actingAs($this->cashier)->get(route('operator.print-jobs.cash'))->assertOk()->assertDontSee('Agregar cajera');
    $this->post(route('operator.print-jobs.cash.cashiers.store'), ['name' => 'Ana', 'phone' => '7441234567'])->assertForbidden();
    $this->actingAs($this->operator)->get(route('operator.print-jobs.cash'))->assertSee('Agregar cajera');
});

it('closes to a cashier every route of the counter that is not of her menus', function () {
    $open = ['index', 'list', 'store', 'queue', 'reprint', 'download', 'qr', 'images', 'images.thumb', 'cash'];
    $closed = collect(Route::getRoutes())
        ->filter(fn ($route) => in_array('operates', $route->gatherMiddleware(), true))
        ->reject(fn ($route) => str_starts_with($route->getName(), 'operator.orders.')
            || in_array(str_replace('operator.print-jobs.', '', $route->getName()), $open, true));
    expect($closed->count())->toBeGreaterThan(40);

    $this->actingAs($this->cashier);
    foreach ($closed as $route) {
        $url = $this->shop->url('/'.preg_replace(['/\{format\}/', '/\{token\}/', '/\{[a-zA-Z]+\}/'], ['cuadrado', '3f2b8c1e-5d47-4a86-9b0a-1c2d3e4f5a6b', '1'], $route->uri()));
        $response = $this->call($route->methods()[0], $url);
        // Either sent to her first page, refused, or there is no such record.
        expect($response->status())->toBeIn([302, 403, 404], $route->getName());
        if ($response->status() === 302) {
            expect($response->headers->get('Location'))->toBe(route('operator.print-jobs.index'), $route->getName());
        }
    }
    $this->put(route('operator.print-jobs.cashier-screen.menus'), ['menus' => ['pdf']])->assertForbidden();
    $this->post(route('operator.print-jobs.close-today'))->assertForbidden();
    expect($this->shop->fresh()->cashier_menus)->toBeNull()->and(User::count())->toBe(2);
});

it('turns menus on and off from the counter, and always leaves one', function () {
    $put = fn (array $menus) => $this->actingAs($this->operator)->put(route('operator.print-jobs.cashier-screen.menus'), ['menus' => $menus]);
    $put(['guests', 'pdf', 'settings'])->assertRedirect(route('operator.print-jobs.index').'#cashier-screen');
    expect($this->shop->fresh()->cashier_menus)->toBe(['pdf', 'guests']);

    $this->actingAs($this->cashier)->get(route('operator.print-jobs.index'))->assertRedirect(route('operator.pdf-tools.index'));
    $this->get(route('operator.print-jobs.guests'))->assertOk()->assertDontSee('>Mostrador</a>', false);
    $this->getJson(route('operator.print-jobs.list'))->assertForbidden();

    $put([])->assertSessionHasErrorsIn('cashierMenus', ['menus']);
    expect($this->shop->fresh()->cashier_menus)->toBe(['pdf', 'guests']);

    // The operator's own menus stay.
    $this->actingAs($this->operator)->get(route('operator.print-jobs.index'))->assertOk();
});

it('lets a cashier register guests but not remove them', function () {
    $this->shop->update(['cashier_menus' => ['guests']]);
    $this->actingAs($this->cashier)->post(route('operator.print-jobs.guests.store'), ['name' => 'Ana', 'country' => '52', 'phone' => '7441234567'])->assertRedirect(route('operator.print-jobs.guests'));
    $guest = Guest::sole();
    $this->get(route('operator.print-jobs.guests'))->assertSee($guest->code)->assertSee('Otro código')->assertDontSee('Quitar a Ana')->assertDontSee('abierto a todos');
    $this->delete(route('operator.print-jobs.guests.destroy', $guest))->assertForbidden();
    expect(Guest::count())->toBe(1);
});

it('creates and removes the cashiers\' accounts from the counter', function () {
    $this->actingAs($this->operator);
    $this->post(route('operator.print-jobs.cashier-screen.store'), ['account_name' => 'Sahori', 'account_email' => 'Sahori@Example.com'])->assertSessionHasNoErrors();
    $account = User::firstWhere('email', 'sahori@example.com');
    expect($account)->role->toBe(UserRole::Cashier)->must_change_pin->toBeTrue()->business_id->toBe($this->shop->id);
    $this->get(route('operator.print-jobs.index'))->assertSee('sahori@example.com');
    $this->post(route('operator.print-jobs.cashier-screen.store'), ['account_name' => '', 'account_email' => 'sahori@example.com'])
        ->assertSessionHasErrorsIn('cashierAccount', ['account_name', 'account_email']);

    // Never the operators' accounts nor another shop's.
    $other = User::factory()->create(['business_id' => Business::factory()->create()->id, 'role' => UserRole::Cashier]);
    $this->delete(route('operator.print-jobs.cashier-screen.destroy', $this->operator))->assertNotFound();
    $this->delete(route('operator.print-jobs.cashier-screen.destroy', $other))->assertNotFound();
    $this->delete(route('operator.print-jobs.cashier-screen.destroy', $account))->assertRedirect();
    expect(User::whereKey($account->id)->exists())->toBeFalse()->and(User::count())->toBe(3);
});

it('logs a cashier in to her first menu, never to another shop', function () {
    $this->shop->update(['cashier_menus' => ['pdf']]);
    $this->post(route('login'), ['email' => $this->cashier->email, 'password' => 'password'])->assertRedirect(route('operator.print-jobs.index'));
    $this->get(route('operator.print-jobs.index'))->assertRedirect(route('operator.pdf-tools.index'));

    onBusiness(Business::factory()->create(['subdomain' => 'lupita']));
    $this->get(route('operator.print-jobs.index'))->assertRedirect(route('login'));
});

it('keeps a cashier out of the platform\'s panel', function () {
    onPlatform();
    $this->actingAs($this->cashier)->get(route('admin.businesses.index'))->assertRedirect(route('login'));
});

function cashierLogin(User $user, string $pin): TestResponse
{
    Auth::logout();
    session()->flush();

    // The per-minute limit by address is not what is tested here.
    return test()->withoutMiddleware(ThrottleRequests::class)->post(route('login'), ['email' => $user->email, 'password' => $pin]);
}

it('makes a cashier choose her PIN the first time', function () {
    $this->cashier->setPin('1234', first: true);
    cashierLogin($this->cashier, '1234')->assertRedirect(route('operator.print-jobs.index'));
    $this->get(route('operator.print-jobs.index'))->assertRedirect(route('operator.print-jobs.pin'));
    $this->getJson(route('operator.print-jobs.list'))->assertForbidden();
    $this->post(route('operator.print-jobs.store'))->assertForbidden();
    $this->get(route('operator.print-jobs.pin'))->assertOk()->assertSee('Elige tu PIN de 4 números');

    $put = fn (string $pin, ?string $again = null) => $this->put(route('operator.print-jobs.pin.update'), ['pin' => $pin, 'pin_confirmation' => $again ?? $pin]);
    foreach (['', '123', '12345', 'abcd', '1234', '7777'] as $bad) {
        $put($bad)->assertSessionHasErrors('pin');
    }
    $put('5820', '5821')->assertSessionHasErrors('pin');
    expect($this->cashier->fresh()->must_change_pin)->toBeTrue();

    $put('5820')->assertSessionHasNoErrors()->assertRedirect(route('operator.print-jobs.index'));
    $this->get(route('operator.print-jobs.index'))->assertOk();
    // Only the first time.
    $this->get(route('operator.print-jobs.pin'))->assertRedirect(route('operator.print-jobs.index'));

    cashierLogin($this->cashier, '1234')->assertSessionHasErrors('email');
    cashierLogin($this->cashier, '5820')->assertSessionHasNoErrors();
});

it('locks a PIN after too many wrong ones until the counter resets it', function () {
    $this->cashier->setPin('5820', first: false);
    foreach (range(1, User::PIN_TRIES - 1) as $try) {
        cashierLogin($this->cashier, '0000')->assertSessionHasErrors('email');
    }
    cashierLogin($this->cashier, '5820')->assertSessionHasNoErrors();
    expect($this->cashier->fresh()->pin_failures)->toBe(0);

    foreach (range(1, User::PIN_TRIES) as $try) {
        cashierLogin($this->cashier, '0000');
    }
    cashierLogin($this->cashier, '5820')->assertSessionHasErrors(['email' => 'Tu PIN se bloqueó por muchos intentos. Pide en la papelería que lo restablezcan.']);
    $this->assertGuest();

    $this->actingAs($this->operator)->get(route('operator.print-jobs.index'))->assertSee('PIN bloqueado por muchos intentos');
    $this->post(route('operator.print-jobs.cashier-screen.reset-pin', $this->cashier))->assertRedirect();
    cashierLogin($this->cashier, '1234')->assertSessionHasNoErrors();
    $this->get(route('operator.print-jobs.index'))->assertRedirect(route('operator.print-jobs.pin'));

    // An operator's password never locks.
    foreach (range(1, User::PIN_TRIES + 1) as $try) {
        cashierLogin($this->operator, 'wrong');
    }
    cashierLogin($this->operator, 'password')->assertSessionHasNoErrors();
});

it('ends the open sessions of a PIN that was reset', function () {
    $this->cashier->setPin('5820', first: false);
    cashierLogin($this->cashier, '5820');
    $this->get(route('operator.print-jobs.index'))->assertOk();

    User::find($this->cashier->id)->setPin('1234', first: true);
    Auth::forgetGuards();
    $this->get(route('operator.print-jobs.pin'))->assertRedirect(route('login'));
    $this->assertGuest();
});

it('resets only the PIN of this shop\'s cashiers', function () {
    $other = User::factory()->create(['business_id' => Business::factory()->create()->id, 'role' => UserRole::Cashier]);
    $this->actingAs($this->operator);
    $this->post(route('operator.print-jobs.cashier-screen.reset-pin', $other))->assertNotFound();
    $this->post(route('operator.print-jobs.cashier-screen.reset-pin', $this->operator))->assertNotFound();
    $this->actingAs($this->cashier)->post(route('operator.print-jobs.cashier-screen.reset-pin', $this->cashier))->assertForbidden();
});
