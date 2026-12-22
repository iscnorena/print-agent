<?php

use App\Enums\ModuleLevel;
use App\Models\BetaTester;
use App\Models\Business;
use App\Models\User;

beforeEach(function () {
    onPlatform();
    $this->superadmin = User::factory()->superadmin()->create();
});

it('sends guests to the login page', function () {
    $this->get(route('admin.businesses.index'))->assertRedirect(route('login'));
});

it('logs out an operator still logged in and asks for a superadmin account', function () {
    $this->actingAs(User::factory()->create())
        ->get(route('admin.businesses.index'))
        ->assertRedirect(route('login'))
        ->assertSessionHasErrors(['email' => 'Entra con una cuenta de superadmin.']);

    $this->assertGuest();
});

it('does not exist on a business host', function () {
    onBusiness(Business::factory()->create());

    $this->actingAs($this->superadmin)
        ->get(route('admin.businesses.index'))
        ->assertNotFound();
});

it('lists every business', function () {
    Business::factory()->create(['name' => 'Papelería Gabbana']);
    Business::factory()->inactive()->create(['name' => 'Papelería Cerrada']);

    $this->actingAs($this->superadmin)
        ->get(route('admin.businesses.index'))
        ->assertOk()
        ->assertSee('Papelería Gabbana')
        ->assertSee('Papelería Cerrada')
        ->assertSee('Inactivo');
});

it('creates a business', function () {
    $this->actingAs($this->superadmin)
        ->post(route('admin.businesses.store'), [
            'name' => 'Papelería Gabbana',
            'subdomain' => ' Gabbana ',
            'custom_domain' => '',
            'primary_color' => '#2457d6',
            'is_active' => '1',
        ])
        ->assertRedirect(route('admin.businesses.index'));

    expect(Business::sole())
        ->name->toBe('Papelería Gabbana')
        ->subdomain->toBe('gabbana')
        ->custom_domain->toBeNull()
        ->primary_color->toBe('#2457D6')
        ->is_active->toBeTrue();
});

it('updates name, color and custom domain', function () {
    $business = Business::factory()->create(['subdomain' => 'gabbana']);

    $this->actingAs($this->superadmin)
        ->put(route('admin.businesses.update', $business), [
            'name' => 'Gabbana Centro',
            'subdomain' => 'gabbana',
            'custom_domain' => 'Mi-Tunel.ngrok-free.dev',
            'primary_color' => '#0F766E',
        ])
        ->assertRedirect(route('admin.businesses.index'));

    expect($business->fresh())
        ->name->toBe('Gabbana Centro')
        ->custom_domain->toBe('mi-tunel.ngrok-free.dev')
        ->primary_color->toBe('#0F766E')
        ->is_active->toBeFalse();
});

it('saves the business WhatsApp number id without spaces', function () {
    $business = Business::factory()->create(['subdomain' => 'gabbana']);

    $this->actingAs($this->superadmin)
        ->put(route('admin.businesses.update', $business), [
            'name' => 'Gabbana',
            'subdomain' => 'gabbana',
            'whatsapp_phone_number_id' => ' 1234 5678 9012 345 ',
            'primary_color' => '#C8157A',
            'is_active' => '1',
        ])
        ->assertRedirect(route('admin.businesses.index'));

    expect($business->fresh()->whatsapp_phone_number_id)->toBe('123456789012345');
});

it('saves the preview watermark text, or clears it back to the business name', function () {
    $business = Business::factory()->create(['name' => 'Gabbana', 'subdomain' => 'gabbana']);
    $save = fn (string $text) => $this->actingAs($this->superadmin)
        ->put(route('admin.businesses.update', $business), [
            'name' => 'Gabbana', 'subdomain' => 'gabbana', 'primary_color' => '#C8157A', 'is_active' => '1', 'watermark_text' => $text,
        ])
        ->assertRedirect(route('admin.businesses.index'));

    $save('  Papelería Gabbana  ');
    expect($business->fresh()->watermarkText())->toBe('Papelería Gabbana');

    $save('');
    expect($business->fresh())->watermark_text->toBeNull()->and($business->fresh()->watermarkText())->toBe('Gabbana');
});

it('saves the WhatsApp of a person at the shop as 10 digits, however it is written', function () {
    $business = Business::factory()->create(['name' => 'Gabbana', 'subdomain' => 'gabbana']);
    $save = fn (string $phone) => $this->actingAs($this->superadmin)
        ->put(route('admin.businesses.update', $business), [
            'name' => 'Gabbana', 'subdomain' => 'gabbana', 'primary_color' => '#C8157A', 'is_active' => '1', 'human_whatsapp' => $phone,
        ]);

    $save('+52 1 741 137 0495')->assertRedirect(route('admin.businesses.index'));
    expect($business->fresh()->human_whatsapp)->toBe('7411370495')
        ->and($business->fresh()->humanChatLink())->toBe('https://wa.me/527411370495');

    $save('12345')->assertSessionHasErrors(['human_whatsapp' => 'Escribe el WhatsApp a 10 dígitos, por ejemplo 741 137 0495.']);
    expect($business->fresh()->human_whatsapp)->toBe('7411370495');

    $save('')->assertRedirect(route('admin.businesses.index'));
    expect($business->fresh()->humanChatLink())->toBeNull();
});

it('saves the bot\'s WhatsApp number, printed on what the bot makes', function () {
    $business = Business::factory()->create(['subdomain' => 'gabbana']);
    $save = fn (string $phone) => $this->actingAs($this->superadmin)->put(route('admin.businesses.update', $business), [
        'name' => 'Gabbana', 'subdomain' => 'gabbana', 'primary_color' => '#C8157A', 'is_active' => '1', 'bot_whatsapp' => $phone,
    ]);

    $save('+52 741 137 0495')->assertRedirect(route('admin.businesses.index'));
    expect($business->fresh()->bot_whatsapp)->toBe('7411370495')
        ->and($business->fresh()->botChatLink())->toBe('https://wa.me/527411370495');

    $save('123')->assertSessionHasErrors('bot_whatsapp');
});

it('keeps customers\' files 7 days unless the business sets otherwise', function () {
    $business = Business::factory()->create(['subdomain' => 'gabbana']);
    expect($business->fresh()->file_retention_days)->toBe(7);

    $put = fn (mixed $days) => $this->actingAs($this->superadmin)->put(route('admin.businesses.update', $business), [
        'name' => 'Gabbana', 'subdomain' => 'gabbana', 'primary_color' => '#C8157A', 'is_active' => '1', 'file_retention_days' => $days,
    ]);

    $put('30')->assertRedirect(route('admin.businesses.index'));
    expect($business->fresh()->file_retention_days)->toBe(30);

    $put('0')->assertSessionHasErrors(['file_retention_days' => 'Escribe los días para borrar los archivos, de 1 a 365.']);
});

it('saves the opening hours per day', function () {
    $business = Business::factory()->create(['subdomain' => 'gabbana']);
    $hours = ['mon' => ['open' => '09:00', 'close' => '18:00'], 'tue' => ['open' => '09:00', 'close' => '18:00'], 'wed' => ['open' => '09:00', 'close' => '18:00'],
        'thu' => ['open' => '09:00', 'close' => '18:00'], 'fri' => ['open' => '09:00', 'close' => '18:00'], 'sat' => ['open' => '09:00', 'close' => '14:00'], 'sun' => ['closed' => '1']];
    $put = fn (array $hours) => $this->actingAs($this->superadmin)->put(route('admin.businesses.update', $business), [
        'name' => 'Gabbana', 'subdomain' => 'gabbana', 'primary_color' => '#C8157A', 'is_active' => '1', 'hours' => $hours,
    ]);

    $put($hours)->assertRedirect(route('admin.businesses.index'));
    expect($business->fresh()->hoursText())->toBe('lunes a viernes de 9 am a 6 pm, sábado de 9 am a 2 pm y domingo cerrado');

    $put(['sat' => ['open' => '14:00', 'close' => '09:00']] + $hours)->assertSessionHasErrors(['opening_hours.sat' => 'El sábado cierra antes de abrir. Revisa las horas.']);
    $put(['mon' => ['open' => '9am', 'close' => '18:00']] + $hours)->assertSessionHasErrors(['opening_hours.mon.0' => 'Escribe las horas así: 09:00.']);

    $this->actingAs($this->superadmin)->get(route('admin.businesses.edit', $business))->assertOk()->assertSee('name="hours[sun][closed]" value="1" checked', false);
});

it('shows the contrast warning for a color white text cannot be read on', function () {
    $business = Business::factory()->create(['primary_color' => '#FFD60A']);

    $this->actingAs($this->superadmin)
        ->get(route('admin.businesses.edit', $business))
        ->assertOk()
        ->assertSee('el texto blanco de los botones se lee mal')
        ->assertDontSee('id="contrast-warning" class="alert alert-warn" style="margin-top: 10px; font-size: 14px;" hidden', false);
});

it('rejects invalid input with clear messages', function (array $input, string $field, string $message) {
    Business::factory()->create(['subdomain' => 'gabbana', 'custom_domain' => 'gabbana.com.mx', 'whatsapp_phone_number_id' => '111222333444555']);

    $this->actingAs($this->superadmin)
        ->post(route('admin.businesses.store'), [
            'name' => 'Otra', 'subdomain' => 'otra', 'primary_color' => '#C8157A', ...$input,
        ])
        ->assertSessionHasErrors([$field => $message]);

    expect(Business::count())->toBe(1);
})->with([
    'taken subdomain' => [['subdomain' => 'gabbana'], 'subdomain', 'Ese subdominio ya lo usa otro negocio.'],
    'reserved subdomain' => [['subdomain' => 'admin'], 'subdomain', 'Ese subdominio está reservado; elige otro.'],
    'bad subdomain' => [['subdomain' => 'papelería'], 'subdomain', 'Usa solo minúsculas, números y guiones (sin espacios ni acentos).'],
    'domain with scheme' => [['custom_domain' => 'https://x.com'], 'custom_domain', 'Escribe solo el dominio, sin https:// ni rutas. Ej. papeleria.com.mx'],
    'taken domain' => [['custom_domain' => 'gabbana.com.mx'], 'custom_domain', 'Ese dominio ya lo usa otro negocio.'],
    'bad color' => [['primary_color' => 'rosa'], 'primary_color', 'El color debe tener el formato #RRGGBB.'],
    'phone instead of number id' => [['whatsapp_phone_number_id' => '+52 744 123 4567'], 'whatsapp_phone_number_id', 'Es un número largo, solo dígitos (no el teléfono). Cópialo de Meta → WhatsApp → Configuración de la API.'],
    'taken WhatsApp number' => [['whatsapp_phone_number_id' => '111222333444555'], 'whatsapp_phone_number_id', 'Ese número de WhatsApp ya está en otro negocio.'],
]);

/** What the form sends: who gets each module, everybody unless said otherwise. */
function moduleFields(array $levels = []): array
{
    return ['modules' => [...array_fill_keys(array_keys(Business::MODULES), 'on'), ...$levels]];
}

it('opens each module to nobody, to beta testers or to everybody', function () {
    $business = Business::factory()->create(['subdomain' => 'gabbana']);
    expect($business->fresh()->moduleLevel(Business::ACTIVITY_WORD_SEARCH))->toBe(ModuleLevel::On)
        ->and($business->fresh()->moduleLevel(Business::MODULE_LOGO))->toBe(ModuleLevel::Off);
    $put = fn (array $fields) => $this->actingAs($this->superadmin)->put(route('admin.businesses.update', $business), [
        'name' => 'Gabbana', 'subdomain' => 'gabbana', 'primary_color' => '#C8157A', 'is_active' => '1', ...$fields,
    ]);

    $levels = ['images' => 'on', 'topics' => 'beta', 'wordsearch' => 'off', 'crossword' => 'off', 'raffle' => 'beta', 'translation' => 'beta', 'logo' => 'off'];
    $put(moduleFields($levels))->assertRedirect(route('admin.businesses.index'));
    $business->refresh();
    expect(collect(Business::MODULES)->map(fn ($name, string $module) => $business->moduleLevel($module)->value)->all())->toBe($levels)
        ->and($business->translates())->toBeTrue();

    // Saving something else leaves them as they were.
    $put([])->assertSessionHasNoErrors();
    expect($business->fresh()->moduleLevel(Business::MODULE_TRANSLATION))->toBe(ModuleLevel::Beta);

    $this->get(route('admin.businesses.edit', $business))->assertOk()
        ->assertSee('Sopa de letras')->assertSee('Solo betatesters')->assertSee('Todavía no hay nadie en la lista');

    $put(moduleFields(['translation' => 'todos']))->assertSessionHasErrors('modules.translation');
    $put(['modules' => ['images' => 'on']])->assertSessionHasErrors('modules');
    expect($business->fresh()->moduleLevel(Business::MODULE_LOGO))->toBe(ModuleLevel::Off);

    $put(moduleFields());
    expect($business->fresh()->beta_modules)->toBe([])->and($business->fresh()->disabled_activities)->toBe([]);
});

it('sets the price per translated page', function () {
    $business = Business::factory()->create(['subdomain' => 'gabbana']);
    $put = fn (array $fields) => $this->actingAs($this->superadmin)->put(route('admin.businesses.update', $business), [
        'name' => 'Gabbana', 'subdomain' => 'gabbana', 'primary_color' => '#C8157A', 'is_active' => '1', ...moduleFields(), ...$fields,
    ]);

    $put(['price_translation' => '1.50'])->assertRedirect(route('admin.businesses.index'));
    expect($business->fresh()->translates())->toBeTrue()->and((float) $business->fresh()->price_translation)->toBe(1.5);
    $put(['price_translation' => '0'])->assertSessionHasErrors(['price_translation' => 'Escribe el precio por página, de 0.50 a 1000 pesos.']);
});

it('keeps the list of beta testers', function () {
    $business = Business::factory()->create(['subdomain' => 'gabbana']);
    $add = fn (string $name, string $phone) => $this->actingAs($this->superadmin)->post(route('admin.businesses.testers.store', $business), ['tester_name' => $name, 'tester_phone' => $phone]);

    $add('Eli', '+52 1 744 123 4567')->assertRedirect(route('admin.businesses.edit', $business).'#testers');
    $tester = BetaTester::sole();
    expect($tester->phone)->toBe('7441234567')->and($tester->business_id)->toBe($business->id);
    $add('Otra vez', '7441234567')->assertSessionHasErrorsIn('tester', ['tester_phone' => 'Ese número ya está en la lista.']);
    $add('', '123')->assertSessionHasErrorsIn('tester', ['tester_name', 'tester_phone']);
    $this->get(route('admin.businesses.edit', $business))->assertSee('744 123 4567')->assertSee('Quitar a Eli');

    // Not through another shop's address.
    $other = Business::factory()->create();
    $this->delete(route('admin.businesses.testers.destroy', [$other, $tester]))->assertNotFound();
    $this->delete(route('admin.businesses.testers.destroy', [$business, $tester]))->assertRedirect();
    expect(BetaTester::count())->toBe(0);
});

it('lets only the superadmin touch the beta testers', function () {
    $business = Business::factory()->create();
    $this->actingAs(User::factory()->create(['business_id' => $business->id]))
        ->post(route('admin.businesses.testers.store', $business), ['tester_name' => 'Eli', 'tester_phone' => '7441234567']);
    expect(BetaTester::count())->toBe(0);
});

it('keeps the account for transfers only when it is complete and its CLABE checks out', function () {
    $business = Business::factory()->create(['subdomain' => 'gabbana']);
    $put = fn (array $fields) => $this->actingAs($this->superadmin)->put(route('admin.businesses.update', $business), [
        'name' => 'Gabbana', 'subdomain' => 'gabbana', 'primary_color' => '#C8157A', 'is_active' => '1', ...$fields,
    ]);

    $put(['transfer_bank' => 'BBVA', 'transfer_clabe' => '0321 8000 0118 3597 19', 'transfer_holder' => ' Ana  Pérez '])->assertSessionHasNoErrors();
    expect($business->fresh()->acceptsTransfers())->toBeTrue()
        ->and($business->fresh()->transfer_clabe)->toBe('032180000118359719')->and($business->fresh()->transfer_holder)->toBe('Ana Pérez');

    // One wrong digit, and one field missing.
    $put(['transfer_bank' => 'BBVA', 'transfer_clabe' => '032180000118359718', 'transfer_holder' => 'Ana Pérez'])->assertSessionHasErrors('transfer_clabe');
    $put(['transfer_bank' => 'BBVA', 'transfer_clabe' => '032180000118359719', 'transfer_holder' => ''])->assertSessionHasErrors('transfer_holder');
    $this->get(route('admin.businesses.edit', $business))->assertOk()->assertSee('Datos para transferencia');

    $put(['transfer_bank' => '', 'transfer_clabe' => '', 'transfer_holder' => ''])->assertSessionHasNoErrors();
    expect($business->fresh()->acceptsTransfers())->toBeFalse();
});

it('saves the bot\'s name, or clears it', function () {
    $business = Business::factory()->create(['name' => 'Gabbana', 'subdomain' => 'gabbana']);
    $save = fn (string $name) => $this->actingAs($this->superadmin)->put(route('admin.businesses.update', $business), [
        'name' => 'Gabbana', 'subdomain' => 'gabbana', 'primary_color' => '#C8157A', 'is_active' => '1', 'bot_name' => $name,
    ]);

    $save('  Gabbana Bot ')->assertRedirect(route('admin.businesses.index'));
    expect($business->fresh()->botIntroduction())->toBe('Gabbana Bot, el asistente de Gabbana');
    $this->get(route('admin.businesses.edit', $business))->assertOk()->assertSee('Nombre del bot')->assertSee('value="Gabbana Bot"', false);

    $save(str_repeat('a', 31))->assertSessionHasErrors('bot_name');
    $save('')->assertSessionHasNoErrors();
    expect($business->fresh()->botIntroduction())->toBe('el asistente de Gabbana');
});
