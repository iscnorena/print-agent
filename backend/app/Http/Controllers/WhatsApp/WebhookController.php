<?php

namespace App\Http\Controllers\WhatsApp;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessIncomingWhatsAppMessage;
use App\Models\Business;
use App\Models\WhatsAppMessage;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * Meta's webhook for every print shop's number. It answers right away and
 * leaves the work to the queue, so Meta never retries for slowness.
 */
class WebhookController extends Controller
{
    /**
     * GET: Meta checks the URL once, when the webhook is configured.
     */
    public function verify(Request $request): Response
    {
        // PHP turns "hub.mode" into "hub_mode".
        $token = (string) config('whatsapp.verify_token');

        if ($request->query('hub_mode') === 'subscribe'
            && $token !== ''
            && hash_equals($token, (string) $request->query('hub_verify_token'))) {
            return response((string) $request->query('hub_challenge'), 200)->header('Content-Type', 'text/plain');
        }

        return response('Forbidden', 403);
    }

    /**
     * POST: new messages and delivery statuses.
     */
    public function receive(Request $request): Response
    {
        foreach ($request->input('entry', []) as $entry) {
            foreach ($entry['changes'] ?? [] as $change) {
                if (($change['field'] ?? null) !== 'messages') {
                    continue;
                }

                $value = $change['value'] ?? [];
                $business = Business::forWhatsAppNumber((string) ($value['metadata']['phone_number_id'] ?? ''));

                if ($business === null) {
                    logger()->notice('WhatsApp: message for a number of no active business', [
                        'phone_number_id' => $value['metadata']['phone_number_id'] ?? null,
                    ]);

                    continue;
                }

                $this->storeIncoming($business, $value);
                $this->updateStatuses($value['statuses'] ?? []);
            }
        }

        return response('EVENT_RECEIVED', 200);
    }

    /**
     * @param  array<string, mixed>  $value
     */
    private function storeIncoming(Business $business, array $value): void
    {
        $contacts = collect($value['contacts'] ?? [])->keyBy('wa_id');

        foreach ($value['messages'] ?? [] as $message) {
            $id = $message['id'] ?? null;

            // Meta retries deliveries: each message is stored and processed only once.
            if ($id === null || WhatsAppMessage::where('wa_message_id', $id)->exists()) {
                continue;
            }

            try {
                $record = WhatsAppMessage::create([
                    'business_id' => $business->id,
                    'wa_message_id' => $id,
                    'direction' => 'in',
                    'type' => mb_substr((string) ($message['type'] ?? 'unknown'), 0, 30),
                    'status' => 'received',
                    'payload' => [
                        'message' => $message,
                        'contact' => $contacts->get($message['from'] ?? '') ?? [],
                    ],
                ]);
            } catch (UniqueConstraintViolationException) {
                continue; // The same delivery arrived twice at once.
            }

            ProcessIncomingWhatsAppMessage::dispatch($record->id)->onQueue(config('whatsapp.queue'));
        }
    }

    /**
     * @param  list<array<string, mixed>>  $statuses
     */
    private function updateStatuses(array $statuses): void
    {
        foreach ($statuses as $status) {
            if (! isset($status['id'], $status['status'])) {
                continue;
            }

            WhatsAppMessage::where('wa_message_id', $status['id'])
                ->where('direction', 'out')
                ->update(['status' => mb_substr((string) $status['status'], 0, 20)]);

            if ($status['status'] === 'failed') {
                logger()->error('WhatsApp: outgoing message failed', [
                    'wa_message_id' => $status['id'],
                    'errors' => $status['errors'] ?? [],
                ]);
            }
        }
    }
}
