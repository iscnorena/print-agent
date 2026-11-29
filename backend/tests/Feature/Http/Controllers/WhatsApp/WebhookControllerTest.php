<?php

use App\Jobs\ProcessIncomingWhatsAppMessage;
use App\Models\Business;
use App\Models\WhatsAppMessage;
use Illuminate\Support\Facades\Queue;
use Illuminate\Testing\TestResponse;

beforeEach(function () {
    config(['whatsapp.app_secret' => 'app-secret', 'whatsapp.verify_token' => 'verify-me']);
    $this->business = Business::factory()->create(['whatsapp_phone_number_id' => '100200300']);
    Queue::fake();
});

/**
 * POST the raw JSON body, signed like Meta does (or with a given signature).
 *
 * @param  array<string, mixed>  $payload
 */
function postSignedWebhook(array $payload, ?string $signature = null): TestResponse
{
    $body = json_encode($payload);
    $signature ??= 'sha256='.hash_hmac('sha256', $body, 'app-secret');

    return test()->call('POST', route('whatsapp.receive'), [], [], [], [
        'CONTENT_TYPE' => 'application/json',
        'HTTP_X_HUB_SIGNATURE_256' => $signature,
    ], $body);
}

describe('verify', function () {
    it('answers Meta\'s challenge with the right token', function () {
        $this->get(route('whatsapp.verify', ['hub.mode' => 'subscribe', 'hub.verify_token' => 'verify-me', 'hub.challenge' => '12345']))
            ->assertOk()
            ->assertSeeText('12345');
    });

    it('refuses a wrong token', function () {
        $this->get(route('whatsapp.verify', ['hub.mode' => 'subscribe', 'hub.verify_token' => 'nope', 'hub.challenge' => '12345']))
            ->assertForbidden();
    });
});

describe('receive', function () {
    it('stores a message for a business number and queues it', function () {
        postSignedWebhook(whatsAppWebhook('100200300', [['type' => 'text', 'text' => ['body' => 'Hola']]]))
            ->assertOk()
            ->assertSeeText('EVENT_RECEIVED');

        $record = WhatsAppMessage::sole();
        expect($record)
            ->business_id->toBe($this->business->id)
            ->direction->toBe('in')
            ->type->toBe('text')
            ->and($record->payload['message']['text']['body'])->toBe('Hola')
            ->and($record->payload['contact']['profile']['name'])->toBe('Ana');

        Queue::assertPushed(ProcessIncomingWhatsAppMessage::class, fn ($job) => $job->messageId === $record->id);
    });

    it('stores a retried message only once', function () {
        $payload = whatsAppWebhook('100200300', [['type' => 'text', 'text' => ['body' => 'Hola']]]);

        postSignedWebhook($payload)->assertOk();
        postSignedWebhook($payload)->assertOk();

        expect(WhatsAppMessage::count())->toBe(1);
        Queue::assertPushed(ProcessIncomingWhatsAppMessage::class, 1);
    });

    it('ignores numbers of no active business', function (string $phoneNumberId) {
        Business::factory()->inactive()->create(['whatsapp_phone_number_id' => '999']);

        postSignedWebhook(whatsAppWebhook($phoneNumberId, [['type' => 'text', 'text' => ['body' => 'Hola']]]))->assertOk();

        expect(WhatsAppMessage::count())->toBe(0);
        Queue::assertNothingPushed();
    })->with(['unknown number' => '555', 'deactivated business' => '999']);

    it('updates the delivery status of a message the bot sent', function () {
        $sent = WhatsAppMessage::create([
            'business_id' => $this->business->id, 'wa_message_id' => 'wamid.out', 'direction' => 'out', 'type' => 'text', 'status' => 'sent',
        ]);
        $payload = whatsAppWebhook('100200300', []);
        $payload['entry'][0]['changes'][0]['value']['statuses'] = [['id' => 'wamid.out', 'status' => 'read']];

        postSignedWebhook($payload)->assertOk();

        expect($sent->fresh()->status)->toBe('read');
    });

    it('rejects a body without Meta\'s signature', function () {
        postSignedWebhook(whatsAppWebhook('100200300', [['type' => 'text', 'text' => ['body' => 'Hola']]]), 'sha256=forged')
            ->assertUnauthorized();

        expect(WhatsAppMessage::count())->toBe(0);
    });

    it('refuses to run without the app secret outside local', function () {
        config(['whatsapp.app_secret' => '']);

        postSignedWebhook(whatsAppWebhook('100200300', []))->assertServerError();
    });

    it('answers on any host, outside the business pages', function () {
        $this->get('http://desconocido.example.com/api/webhook/whatsapp?hub.mode=subscribe&hub.verify_token=verify-me&hub.challenge=7')
            ->assertOk()
            ->assertSeeText('7');
    });
});
