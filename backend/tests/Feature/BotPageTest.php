<?php

use App\Enums\BusinessPlan;
use App\Jobs\ProcessIncomingWhatsAppMessage;
use App\Models\Business;

/*
| /bot presents a shop's bot ("Gabbana Bot") and opens its chat.
*/

beforeEach(function (): void {
    $this->shop = onBusiness(Business::factory()->create(['subdomain' => 'gabbana', 'bot_whatsapp' => '7201369593', 'file_retention_days' => 7]));
});

it('presents the bot and opens its chat', function (): void {
    $this->get('/bot')->assertOk()
        ->assertSee('Soy Gabbana Bot')
        ->assertSee('https://wa.me/527201369593?text=Hola', false)
        ->assertSee('720 136 9593')
        ->assertSee('a los 7 días')
        ->assertDontSee('solo a invitados');
});

it('says it is only for guests while it is', function (): void {
    $this->shop->update(['guests_only' => true]);
    $this->get('/bot')->assertOk()->assertSee('solo a invitados');
});

it('announces only the extras everybody gets', function (): void {
    $this->shop->update(['offers_translation' => true, 'offers_logo' => true, 'beta_modules' => [Business::MODULE_LOGO], 'disabled_activities' => [Business::ACTIVITY_CROSSWORD]]);
    $this->get('/bot')->assertOk()->assertSee('Traducciones')->assertSee('Sopas de letras')->assertDontSee('Logos animados')->assertDontSee('Crucigramas');
});

it('does not exist without a chat to open', function (): void {
    $this->shop->update(['bot_whatsapp' => null]);
    $this->get('/bot')->assertNotFound();
});

it('does not exist for a shop whose bot has no page of its own', function (): void {
    $this->shop->update(['subdomain' => 'lupita']);
    onBusiness($this->shop->fresh());
    $this->get('/bot')->assertNotFound();
});

it('introduces itself by its name, except to the customers of an Apoyo shop', function (): void {
    $this->shop->update(['name' => 'Papelería Gabbana', 'plan' => BusinessPlan::Package]);
    expect(ProcessIncomingWhatsAppMessage::greeting($this->shop))->toStartWith('Hola, soy el asistente de Papelería Gabbana.');

    $this->shop->update(['bot_name' => 'Gabbana Bot']);
    expect(ProcessIncomingWhatsAppMessage::greeting($this->shop))->toStartWith('Hola, soy Gabbana Bot, el asistente de Papelería Gabbana.');

    $support = Business::factory()->create(['plan' => BusinessPlan::Support, 'host_business_id' => $this->shop->id, 'bot_name' => 'Otro']);
    expect(ProcessIncomingWhatsAppMessage::greeting($support))->toStartWith('Hola, soy tu asistente para imprimir.');
});
