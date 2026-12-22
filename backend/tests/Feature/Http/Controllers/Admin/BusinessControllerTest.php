<?php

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

it('turns the bot activities on and off, all on by default', function () {
    $business = Business::factory()->create(['subdomain' => 'gabbana']);
    expect($business->fresh()->offers(Business::ACTIVITY_WORD_SEARCH))->toBeTrue();

    $put = fn (array $on) => $this->actingAs($this->superadmin)->put(route('admin.businesses.update', $business), [
        'name' => 'Gabbana', 'subdomain' => 'gabbana', 'primary_color' => '#C8157A', 'is_active' => '1',
        'activities_shown' => '1', 'activities' => $on,
    ])->assertRedirect(route('admin.businesses.index'));

    $put([Business::ACTIVITY_IMAGES, Business::ACTIVITY_TOPICS]);
    $business->refresh();
    expect($business->disabled_activities)->toBe([Business::ACTIVITY_WORD_SEARCH, Business::ACTIVITY_CROSSWORD, Business::ACTIVITY_RAFFLE])
        ->and($business->offers(Business::ACTIVITY_IMAGES))->toBeTrue()
        ->and($business->offers(Business::ACTIVITY_CROSSWORD))->toBeFalse();

    $put([]);
    expect($business->fresh()->disabled_activities)->toBe(array_keys(Business::ACTIVITIES));

    $this->actingAs($this->superadmin)->get(route('admin.businesses.edit', $business))
        ->assertOk()
        ->assertSee('Tareas y actividades del bot')
        ->assertSee('Sopa de letras');
});

it('turns translations on and sets their price per page', function () {
    $business = Business::factory()->create(['subdomain' => 'gabbana']);
    expect($business->fresh()->translates())->toBeFalse();
    $put = fn (array $fields) => $this->actingAs($this->superadmin)->put(route('admin.businesses.update', $business), [
        'name' => 'Gabbana', 'subdomain' => 'gabbana', 'primary_color' => '#C8157A', 'is_active' => '1', 'translation_shown' => '1', ...$fields,
    ]);

    $put(['offers_translation' => '1', 'price_translation' => '1.50'])->assertRedirect(route('admin.businesses.index'));
    expect($business->fresh()->translates())->toBeTrue()->and((float) $business->fresh()->price_translation)->toBe(1.5);

    $put(['price_translation' => '0'])->assertSessionHasErrors(['price_translation' => 'Escribe el precio por página, de 0.50 a 1000 pesos.']);
    $put(['price_translation' => '1'])->assertSessionHasNoErrors();
    expect($business->fresh()->translates())->toBeFalse();

    $this->actingAs($this->superadmin)->get(route('admin.businesses.edit', $business))->assertOk()->assertSee('Ofrecer traducciones');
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
