<?php

use App\Enums\Channel;
use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Enums\OrderStep;
use App\Enums\QrSource;
use App\Jobs\AskAboutRafflePhotos;
use App\Jobs\ProcessIncomingWhatsAppMessage;
use App\Jobs\SummarizeOrder;
use App\Models\BankImage;
use App\Models\Business;
use App\Models\Customer;
use App\Models\CustomerSearch;
use App\Models\Location;
use App\Models\Order;
use App\Models\QrArrival;
use App\Models\WhatsAppMessage;
use App\Services\Bank\BankCurator;
use App\Services\Bot\ImageSearchConversation;
use App\Services\Bot\PuzzleConversation;
use App\Services\Bot\RaffleConversation;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;

const GRAPH = 'https://graph.facebook.com/v25.0';

beforeEach(function () {
    // A Wednesday at 11 am, with the shop open.
    $this->travelTo(Carbon::parse('2026-12-09 11:00', 'America/Mexico_City'));
    config([
        'whatsapp.token' => 'token',
        'whatsapp.base_url' => 'https://graph.facebook.com',
        'whatsapp.api_version' => 'v25.0',
        'whatsapp.collect_seconds' => 15,
        'whatsapp.max_media_kb' => 2048,
    ]);
    Storage::fake(config('printing.disk'));
    // Only the delayed summary is faked; the message job itself runs for real.
    Queue::fake([SummarizeOrder::class, AskAboutRafflePhotos::class]);

    $this->business = Business::factory()->create(['name' => 'Papelería Gabbana', 'whatsapp_phone_number_id' => '100200300']);
    $this->location = Location::factory()->create(['business_id' => $this->business->id]);
    $this->pdf = file_get_contents(base_path('tests/Fixtures/one-page.pdf'));
    $this->jpg = base64_decode('/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAAMCAgICAgMCAgIDAwMDBAYEBAQEBAgGBgUGCQgKCgkICQkKDA8MCgsOCwkJDRENDg8QEBEQCgwSExIQEw8QEBD/yQALCAABAAEBAREA/8wABgAQEAX/2gAIAQEAAD8A0s8g/9k=');
});

/**
 * Fake Meta: the business number accepts messages and each media id serves the given file.
 *
 * @param  array<string, array{mime: string, body: string, size?: int}>  $media
 */
function fakeMeta(array $media = []): void
{
    $responses = [GRAPH.'/100200300/messages' => fn () => Http::response(['messages' => [['id' => 'wamid.out.'.fake()->uuid()]]])];

    foreach ($media as $id => $file) {
        $responses[GRAPH.'/'.$id] = Http::response([
            'url' => "https://lookaside.fbsbx.com/{$id}",
            'mime_type' => $file['mime'],
            'file_size' => $file['size'] ?? strlen($file['body']),
        ]);
        $responses["https://lookaside.fbsbx.com/{$id}"] = Http::response($file['body']);
    }

    Http::fake($responses);
}

/**
 * Store an incoming message like the webhook does and process it right away.
 *
 * @param  array<string, mixed>  $message
 */
function receive(Business $business, array $message, string $from = '5217441234567'): WhatsAppMessage
{
    $payload = whatsAppWebhook((string) $business->whatsapp_phone_number_id, [$message], $from)['entry'][0]['changes'][0]['value'];

    $record = WhatsAppMessage::create([
        'business_id' => $business->id,
        'wa_message_id' => $payload['messages'][0]['id'],
        'direction' => 'in',
        'type' => $message['type'],
        'status' => 'received',
        'payload' => ['message' => $payload['messages'][0], 'contact' => $payload['contacts'][0]],
    ]);

    ProcessIncomingWhatsAppMessage::dispatchSync($record->id);

    return $record->fresh();
}

/**
 * Text messages the bot sent (read receipts excluded).
 *
 * @return list<string>
 */
function sentTexts(): array
{
    return Http::recorded()
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/messages') && ($request['type'] ?? null) === 'text')
        ->map(fn (Request $request): string => $request['text']['body'])
        ->values()
        ->all();
}

it('puts a PDF into a new order and schedules the summary', function () {
    fakeMeta(['media-pdf' => ['mime' => 'application/pdf', 'body' => $this->pdf]]);

    $record = receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-pdf', 'filename' => 'tarea.pdf', 'mime_type' => 'application/pdf']]);

    $order = Order::with('files', 'customer')->sole();
    $file = $order->files->sole();

    expect($order)
        ->status->toBe(OrderStatus::Collecting)
        ->business_id->toBe($this->business->id)
        ->location_id->toBe($this->location->id)
        ->and($order->customer)
        ->phone->toBe('7441234567')
        ->wa_id->toBe('5217441234567')
        ->profile_name->toBe('Ana')
        ->and($file)
        ->kind->toBe(OrderFileKind::Pdf)
        ->original_name->toBe('tarea.pdf')
        ->wa_media_id->toBe('media-pdf')
        ->and(Storage::disk(config('printing.disk'))->get($file->path))->toBe($this->pdf)
        ->and($record)
        ->status->toBe('processed')
        ->customer_id->toBe($order->customer_id);

    Queue::assertPushed(SummarizeOrder::class, fn ($job) => $job->orderId === $order->id && $job->delay !== null);
    expect(sentTexts())->toBe([]);

    Http::assertSent(fn (Request $request) => ($request['status'] ?? null) === 'read' && $request['message_id'] === $record->wa_message_id);
});

it('adds files sent in a row to the same order', function () {
    fakeMeta([
        'media-pdf' => ['mime' => 'application/pdf', 'body' => $this->pdf],
        'media-photo' => ['mime' => 'image/jpeg', 'body' => $this->jpg],
    ]);

    receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-pdf', 'filename' => 'tarea.pdf']]);
    receive($this->business, ['type' => 'image', 'image' => ['id' => 'media-photo', 'mime_type' => 'image/jpeg']]);

    $order = Order::sole();
    expect($order->files->pluck('kind')->all())->toBe([OrderFileKind::Pdf, OrderFileKind::Image])
        ->and($order->filesSummary())->toBe(['tarea.pdf', '1 foto']);
});

it('recognises a customer who already used the web page', function () {
    $customer = Customer::factory()->create(['business_id' => $this->business->id, 'phone' => '7441234567', 'wa_id' => null, 'profile_name' => 'Ana López']);
    fakeMeta();

    receive($this->business, ['type' => 'text', 'text' => ['body' => 'Hola']]);

    expect(Customer::count())->toBe(1)
        ->and($customer->fresh())
        ->wa_id->toBe('5217441234567')
        ->profile_name->toBe('Ana López');
});

it('greets a customer without an open order with a button to print', function () {
    fakeMeta();
    $this->business->update(['disabled_activities' => array_keys(Business::ACTIVITIES)]);

    receive($this->business, ['type' => 'text', 'text' => ['body' => 'Hola']]);

    Http::assertSent(fn (Request $request): bool => ($request['to'] ?? null) === '527441234567'
        && ($request['type'] ?? null) === 'interactive'
        && $request['interactive']['body']['text'] === 'Hola, soy el asistente de Papelería Gabbana. Mándame tus archivos o tus fotos y te digo cuánto cuesta imprimirlos.'
        && $request['interactive']['action']['buttons'] === [['type' => 'reply', 'reply' => ['id' => 'print', 'title' => 'Quiero imprimir']]]);
    expect(sentTexts())->toBe([]);
});

it('greets who comes from a printed code and notes where it was', function () {
    fakeMeta();
    $fromCode = ['type' => 'text', 'text' => ['body' => 'Hola, vi su código en una sopa de letras']];

    receive($this->business, $fromCode);
    receive($this->business, $fromCode);

    expect(QrArrival::orderBy('id')->get()->map(fn (QrArrival $arrival): array => [$arrival->source, $arrival->is_new_customer])->all())
        ->toBe([[QrSource::WordSearch, true], [QrSource::WordSearch, false]]);
    // The greeting, not the questions to make a word search.
    Http::assertSent(fn (Request $request): bool => str_starts_with($request['interactive']['body']['text'] ?? '', 'Hola, soy el asistente de Papelería Gabbana'));
});

it('asks for the files when the customer wants to print', function (array $message) {
    fakeMeta();
    $this->business->update(['human_whatsapp' => '7411370495']);

    receive($this->business, $message);

    expect(sentTexts())->toBe(['Va. Mándame tus archivos o tus fotos; puedes mandar varios seguidos. Cuando terminen de llegar te digo cuánto cuesta.']);
})->with([
    'button' => [['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'print', 'title' => 'Quiero imprimir']]]],
    'typed' => [['type' => 'text', 'text' => ['body' => 'Quiero imprimir']]],
    'question' => [['type' => 'text', 'text' => ['body' => '¿Tienen impresión a color?']]],
]);

describe('a person at the shop', function () {
    beforeEach(function () {
        $this->business->update(['human_whatsapp' => '7411370495']);
        fakeMeta();
    });

    it('offers a button to talk to someone in the greeting', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Hola']]);

        Http::assertSent(fn (Request $request): bool => ($request['type'] ?? null) === 'interactive'
            && str_starts_with($request['interactive']['body']['text'], 'Hola, soy el asistente de Papelería Gabbana.')
            && str_ends_with($request['interactive']['body']['text'], 'toca Hablar con alguien.')
            && array_column($request['interactive']['action']['buttons'], 'reply') === [['id' => 'print', 'title' => 'Quiero imprimir'], ['id' => 'activities', 'title' => 'Tareas y actividades'], ['id' => 'human', 'title' => 'Hablar con alguien']]);
        expect(sentTexts())->toBe([]);
    });

    it('sends the customer to that person from the button or when asking for merchandise', function (array $message, string $what) {
        receive($this->business, $message);

        expect(sentTexts())->toBe(["Para {$what} te atiende una persona de Papelería Gabbana. Escríbele aquí: https://wa.me/527411370495\n\nSi también quieres imprimir, mándame tus archivos por aquí."]);
    })->with([
        'button' => [['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'human', 'title' => 'Hablar con alguien']]], 'eso'],
        'merchandise' => [['type' => 'text', 'text' => ['body' => '¿Venden cartulinas?']], 'comprar productos de la papelería'],
        'a person' => [['type' => 'text', 'text' => ['body' => 'quiero hablar con una persona']], 'eso'],
        'paperwork' => [['type' => 'text', 'text' => ['body' => 'Ocupo sacar mi acta de nacimiento']], 'trámites como actas, CURP o constancias'],
        'editing' => [['type' => 'text', 'text' => ['body' => '¿Le pueden poner fondo a una foto?']], 'diseñar o editar imágenes'],
    ]);

    it('tells which things a person sees', function (string $text, bool $hasOrder, ?string $topic) {
        expect(ProcessIncomingWhatsAppMessage::personTopic($text, $hasOrder))->toBe($topic);
    })->with([
        ['¿Me imprime la CURP?', false, null],
        ['Necesito tramitar mi constancia del SAT', false, 'paperwork'],
        ['¿Tienen foami?', true, 'products'],
        ['¿Tienen color?', true, null],
        ['Imprímelo a colores', false, null],
        ['¿Me lo engargolan?', true, 'products'],
        ['Quítale el fondo', false, 'editing'],
        ['imprime este diseño', false, null],
    ]);

    it('answers a person while the order goes on', function () {
        fakeMeta(['media-pdf' => ['mime' => 'application/pdf', 'body' => $this->pdf]]);

        receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-pdf', 'filename' => 'tarea.pdf']]);
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'y una cartulina blanca']]);

        expect(sentTexts())->toBe(["Para comprar productos de la papelería te atiende una persona de Papelería Gabbana. Escríbele aquí: https://wa.me/527411370495\n\nTu pedido de impresión sigue aquí."])
            ->and(Order::sole()->files)->toHaveCount(1);
    });

    it('does not take the words as a request while an order is open', function () {
        fakeMeta(['media-pdf' => ['mime' => 'application/pdf', 'body' => $this->pdf]]);
        $this->business->update(['human_whatsapp' => '7411370495']);

        receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-pdf', 'filename' => 'tarea.pdf']]);
        receive($this->business, ['type' => 'text', 'text' => ['body' => '¿tienen color?']]);

        expect(sentTexts())->toBe([]);
    });
});

it('stays quiet on text while files are still arriving', function () {
    fakeMeta(['media-pdf' => ['mime' => 'application/pdf', 'body' => $this->pdf]]);

    receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-pdf', 'filename' => 'tarea.pdf']]);
    receive($this->business, ['type' => 'text', 'text' => ['body' => 'es para hoy']]);

    expect(sentTexts())->toBe([]);
});

it('explains what it cannot receive', function (array $message, array $media, string $reply) {
    fakeMeta($media);

    receive($this->business, $message);

    expect(Order::count())->toBe(0)
        ->and(sentTexts())->toBe([$reply]);
    Queue::assertNotPushed(SummarizeOrder::class);
})->with([
    'ZIP file' => [
        ['type' => 'document', 'document' => ['id' => 'media-zip', 'filename' => 'fotos.zip']],
        ['media-zip' => ['mime' => 'application/zip', 'body' => "PK\x03\x04"]],
        'Ese tipo de archivo no lo puedo imprimir. Recibo PDF, Word, Excel, PowerPoint, Publisher y fotos (JPG, PNG, HEIC o WEBP).',
    ],
    'voice note' => [
        ['type' => 'audio', 'audio' => ['id' => 'media-audio', 'voice' => true]],
        [],
        'No puedo escuchar audios. ¿Me lo escribes? Si es para imprimir, mándame tus archivos o fotos.',
    ],
    'message Meta could not hand over' => [
        ['type' => 'unsupported', 'unsupported' => ['type' => 'unknown'], 'errors' => [['code' => 131060, 'title' => 'This message is unavailable.']]],
        [],
        'No alcancé a ver tu mensaje. ¿Me lo vuelves a mandar? Si quieres imprimir, mándame tus archivos o tus fotos.',
    ],
    'message type WhatsApp does not support' => [
        ['type' => 'unsupported', 'unsupported' => ['type' => 'poll'], 'errors' => [['code' => 131051, 'title' => 'Message type unknown']]],
        [],
        'Ese tipo de archivo no lo puedo imprimir. Recibo PDF, Word, Excel, PowerPoint, Publisher y fotos (JPG, PNG, HEIC o WEBP).',
    ],
    'Word file that is not really one' => [
        ['type' => 'document', 'document' => ['id' => 'media-doc', 'filename' => 'tarea.docx']],
        ['media-doc' => ['mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'body' => 'MZ executable']],
        'No pude abrir ese archivo; parece dañado. ¿Me lo vuelves a mandar?',
    ],
    'too large' => [
        ['type' => 'document', 'document' => ['id' => 'media-big', 'filename' => 'libro.pdf']],
        ['media-big' => ['mime' => 'application/pdf', 'body' => '%PDF-1.7', 'size' => 3 * 1024 * 1024]],
        'Ese archivo pesa más de 2 MB y no lo puedo recibir. ¿Me mandas uno más ligero?',
    ],
    'not really a PDF' => [
        ['type' => 'document', 'document' => ['id' => 'media-fake', 'filename' => 'virus.pdf']],
        ['media-fake' => ['mime' => 'application/pdf', 'body' => 'MZ executable']],
        'No pude abrir ese archivo; parece dañado. ¿Me lo vuelves a mandar?',
    ],
]);

it('asks to resend when Meta cannot hand over the file', function () {
    Http::fake([
        GRAPH.'/100200300/messages' => Http::response(['messages' => [['id' => 'wamid.out']]]),
        GRAPH.'/media-lost' => Http::response(['error' => ['message' => 'gone']], 404),
    ]);

    receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-lost', 'filename' => 'tarea.pdf']]);

    expect(Order::count())->toBe(0)
        ->and(sentTexts())->toBe(['No pude descargar tu archivo. ¿Me lo vuelves a mandar?']);
});

it('tells the customer when the business has nowhere to receive files', function () {
    $this->location->update(['is_active' => false]);
    fakeMeta(['media-pdf' => ['mime' => 'application/pdf', 'body' => $this->pdf]]);

    receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-pdf', 'filename' => 'tarea.pdf']]);

    expect(Order::count())->toBe(0)
        ->and(sentTexts())->toBe(['Por el momento no estamos recibiendo archivos por aquí. Pasa a la papelería y con gusto te atendemos.']);
});

it('keeps each business\'s customers and orders apart', function () {
    $other = Business::factory()->create(['whatsapp_phone_number_id' => '400500600']);
    Location::factory()->create(['business_id' => $other->id]);
    fakeMeta(['media-pdf' => ['mime' => 'application/pdf', 'body' => $this->pdf]]);
    Http::fake([GRAPH.'/400500600/messages' => Http::response(['messages' => [['id' => 'wamid.x']]])]);

    receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-pdf', 'filename' => 'a.pdf']]);
    receive($other, ['type' => 'text', 'text' => ['body' => 'Hola']]);

    expect(Customer::where('phone', '7441234567')->pluck('business_id')->sort()->values()->all())
        ->toBe(collect([$this->business->id, $other->id])->sort()->values()->all())
        ->and(Order::sole()->business_id)->toBe($this->business->id);
});

it('passes a tapped button to the order\'s questions', function () {
    fakeMeta();
    $customer = Customer::factory()->create(['business_id' => $this->business->id, 'phone' => '7441234567', 'wa_id' => '5217441234567']);
    $order = Order::factory()->create([
        'business_id' => $this->business->id, 'location_id' => $this->location->id, 'customer_id' => $customer->id,
        'status' => OrderStatus::Quoting, 'step' => OrderStep::Color,
    ]);
    $order->files()->create(['kind' => OrderFileKind::Pdf, 'original_name' => 'a.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1, 'path' => 'a.pdf', 'pages' => 1, 'page_color_areas' => [0.0]]);

    receive($this->business, ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'color:0', 'title' => 'Blanco y negro']]]);

    expect($order->fresh())->color->toBeFalse()->step->toBe(OrderStep::Copies);
});

it('cancels an order while files are still arriving', function () {
    fakeMeta(['media-pdf' => ['mime' => 'application/pdf', 'body' => $this->pdf]]);
    receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-pdf', 'filename' => 'a.pdf']]);

    receive($this->business, ['type' => 'text', 'text' => ['body' => 'cancelar']]);

    expect(Order::sole()->status)->toBe(OrderStatus::Cancelled)
        ->and(sentTexts())->toBe(['Cancelé tu pedido. Cuando quieras imprimir algo, mándame tus archivos.']);
});

describe('an abandoned order whose files are kept', function () {
    beforeEach(function () {
        $customer = Customer::factory()->create(['business_id' => $this->business->id, 'phone' => '7441234567', 'wa_id' => '5217441234567']);
        $this->abandoned = Order::factory()->create([
            'business_id' => $this->business->id, 'location_id' => $this->location->id, 'customer_id' => $customer->id,
            'status' => OrderStatus::Abandoned, 'step' => OrderStep::Copies, 'color' => false,
            'abandoned_at' => now()->subHour(), 'last_message_at' => now()->subHours(25),
        ]);
        $this->abandoned->files()->create(['kind' => OrderFileKind::Pdf, 'original_name' => 'a.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1, 'path' => 'a.pdf', 'pages' => 1, 'page_color_areas' => [0.0]]);
    });

    it('is picked up where it was when the customer writes again', function () {
        fakeMeta();

        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Hola, sigo aquí']]);

        expect($this->abandoned->fresh())
            ->status->toBe(OrderStatus::Quoting)
            ->abandoned_at->toBeNull()
            ->last_message_at->toBeGreaterThan(now()->subMinute())
            ->and(sentTexts())->toBe(['Retomé tu pedido pendiente.']);
        Http::assertSent(fn (Request $request) => ($request['interactive']['body']['text'] ?? null) === '¿Cuántas copias quieres?');
    });

    it('takes a tapped button as the answer', function () {
        fakeMeta();

        receive($this->business, ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'copies:2', 'title' => '2 copias']]]);

        expect($this->abandoned->fresh())->status->toBe(OrderStatus::Quoting)->copies->toBe(2)->step->toBe(OrderStep::Review);
    });

    it('gets the new files the customer sends', function () {
        fakeMeta(['media-pdf' => ['mime' => 'application/pdf', 'body' => $this->pdf]]);

        receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-pdf', 'filename' => 'b.pdf']]);

        expect(Order::count())->toBe(1)
            ->and($this->abandoned->fresh())->status->toBe(OrderStatus::Collecting)->abandoned_at->toBeNull()
            ->and($this->abandoned->files()->count())->toBe(2);
    });

    it('can still be cancelled', function () {
        fakeMeta();

        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Cancelar']]);

        expect($this->abandoned->fresh()->status)->toBe(OrderStatus::Cancelled);
    });
});

it('does not process the same message twice', function () {
    fakeMeta();
    $record = receive($this->business, ['type' => 'text', 'text' => ['body' => 'Quiero imprimir']]);

    ProcessIncomingWhatsAppMessage::dispatchSync($record->id);

    expect(sentTexts())->toHaveCount(1);
});

it('converts a Word file to PDF and keeps both', function () {
    $docx = "PK\x03\x04 word";
    $seen = [];
    fakeConverter($this->pdf, function (string $contents, string $extension) use (&$seen): void {
        $seen = [$contents, $extension];
    });
    fakeMeta(['media-doc' => ['mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'body' => $docx]]);

    receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-doc', 'filename' => 'Tarea.docx']]);

    $order = Order::with('files')->sole();
    $file = $order->files->sole();
    $disk = Storage::disk(config('printing.disk'));

    expect($seen)->toBe([$docx, 'docx'])
        ->and($file)
        ->kind->toBe(OrderFileKind::Document)
        ->pages->toBe(1)
        ->and($file->path)->toEndWith('.docx')
        ->and($disk->get($file->path))->toBe($docx)
        ->and($file->pdf_path)->toEndWith('.pdf')
        ->and($disk->get($file->pdf_path))->toBe($this->pdf)
        ->and($file->printablePath())->toBe($file->pdf_path)
        ->and($order->filesSummary())->toBe(['Tarea.docx (1 página)'])
        ->and(sentTexts())->toBe([]);
    Queue::assertPushed(SummarizeOrder::class);
});

it('takes Publisher and Excel files that phones send as a generic type, by their name', function (string $filename, string $mime, string $body, string $extension) {
    $seen = null;
    fakeConverter($this->pdf, function (string $contents, string $ext) use (&$seen): void {
        $seen = $ext;
    });
    fakeMeta(['media-doc' => ['mime' => $mime, 'body' => $body]]);

    receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-doc', 'filename' => $filename]]);

    expect($seen)->toBe($extension)
        ->and(Order::sole()->files->sole()->kind)->toBe(OrderFileKind::Document);
})->with([
    'Publisher' => ['Invitación.pub', 'application/octet-stream', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1 pub", 'pub'],
    'Excel as zip' => ['lista.xlsx', 'application/zip', "PK\x03\x04 xlsx", 'xlsx'],
    'old Word' => ['oficio.doc', 'application/msword', "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1 doc", 'doc'],
]);

it('asks for a PDF when the document cannot be converted', function () {
    fakeConverter(null);
    fakeMeta(['media-pub' => ['mime' => 'application/vnd.ms-publisher', 'body' => "\xD0\xCF\x11\xE0\xA1\xB1\x1A\xE1 pub"]]);

    receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-pub', 'filename' => 'volante.pub']]);

    expect(Order::count())->toBe(0)
        ->and(sentTexts())->toBe(['No pude abrir ese archivo de Publisher. ¿Me lo mandas en PDF? (En Publisher: Archivo → Guardar como → PDF.)']);
    Queue::assertNotPushed(SummarizeOrder::class);
});

it('turns iPhone HEIC photos sent as a document into JPEG and keeps their size', function () {
    $dir = fakeHeifConvert(photoJpeg(200, 10, 10, 300, 500));
    fakeMeta(['media-heic' => ['mime' => 'application/octet-stream', 'body' => "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic data"]]);

    receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-heic', 'filename' => 'IMG_0001.HEIC']]);

    $file = Order::sole()->files->sole();
    expect($file)
        ->kind->toBe(OrderFileKind::Image)
        ->original_name->toBe('IMG_0001.HEIC')
        ->mime->toBe('image/jpeg')
        ->width->toBe(300)
        ->height->toBe(500)
        ->and($file->path)->toEndWith('.jpg')
        ->and(Storage::disk(config('printing.disk'))->get($file->path))->toStartWith("\xFF\xD8\xFF")
        ->and(sentTexts())->toBe([]);
    File::deleteDirectory($dir);
});

it('turns WEBP pictures into JPEG', function () {
    $image = imagecreatetruecolor(60, 40);
    ob_start();
    imagewebp($image);
    fakeMeta(['media-webp' => ['mime' => 'image/webp', 'body' => (string) ob_get_clean()]]);

    receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-webp', 'filename' => 'dibujo.webp']]);

    expect(Order::sole()->files->sole())
        ->kind->toBe(OrderFileKind::Image)->mime->toBe('image/jpeg')->width->toBe(60)->height->toBe(40);
});

it('keeps the size of photos sent as photos', function () {
    fakeMeta(['media-photo' => ['mime' => 'image/jpeg', 'body' => photoJpeg(10, 10, 10, 1600, 1200)]]);

    receive($this->business, ['type' => 'image', 'image' => ['id' => 'media-photo', 'mime_type' => 'image/jpeg']]);

    expect(Order::sole()->files->sole())->width->toBe(1600)->height->toBe(1200);
});

it('asks for the photo another way when a HEIC cannot be read', function () {
    config(['documents.heif_convert' => '/nonexistent/heif-convert']);
    fakeMeta(['media-heic' => ['mime' => 'image/heic', 'body' => "\x00\x00\x00\x18ftypheic\x00\x00\x00\x00mif1heic data"]]);

    receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-heic', 'filename' => 'IMG_0002.HEIC']]);

    expect(Order::count())->toBe(0)
        ->and(sentTexts())->toBe(['No pude abrir esa foto. ¿Me la mandas como foto (no como documento) o en JPG?']);
});

describe('image search', function () {
    beforeEach(function () {
        config(['services.pixabay.key' => 'test-key']);
        Storage::fake(config('printing.disk'));
        fakeMeta();
        fakePixabay(8);
        Http::fake([GRAPH.'/100200300/media' => Http::response(['id' => 'media-sheet'])]);
        Sleep::fake();
    });

    /**
     * What the bot sent of a type ("image", "interactive"…).
     *
     * @return list<array<string, mixed>>
     */
    function sentOf(string $type): array
    {
        return Http::recorded()
            ->map(fn (array $pair): Request => $pair[0])
            ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/messages') && ($request['type'] ?? null) === $type)
            ->map(fn (Request $request): array => $request->data())
            ->values()
            ->all();
    }

    /**
     * The buttons under each picture sent: [id => title].
     *
     * @return list<array<string, string>>
     */
    function pictureButtons(): array
    {
        return array_map(fn (array $message): array => array_column(array_column($message['interactive']['action']['buttons'], 'reply'), 'title', 'id'),
            array_values(array_filter(sentOf('interactive'), fn (array $message): bool => ($message['interactive']['header']['image']['id'] ?? null) === 'media-sheet')));
    }

    function tapPicture(Business $business, string $id): void
    {
        receive($business, ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => $id, 'title' => 'x']]]);
    }

    it('offers it in the greeting', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Hola']]);

        $greeting = sentOf('interactive')[0]['interactive'];
        expect($greeting['body']['text'])->toEndWith('También te ayudo con tus tareas: imágenes, monografías, sopas de letras y crucigramas. Si vas a hacer una rifa, te armo la lista.')
            ->and(array_column($greeting['action']['buttons'], 'reply'))->toBe([['id' => 'print', 'title' => 'Quiero imprimir'], ['id' => 'activities', 'title' => 'Tareas y actividades']]);
    });

    it('lists the activities behind the greeting button and starts the search from it', function () {
        receive($this->business, ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'activities', 'title' => 'Tareas y actividades']]]);

        expect(array_column(sentOf('interactive')[0]['interactive']['action']['sections'][0]['rows'], 'title', 'id'))->toBe([
            'act:images' => 'Buscar imagen',
            'act:topics' => 'Monografías y biografías',
            'act:wordsearch' => 'Sopa de letras',
            'act:crossword' => 'Crucigrama',
            'act:raffle' => 'Lista de rifa',
        ]);

        receive($this->business, ['type' => 'interactive', 'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'act:images', 'title' => 'Buscar imagen']]]);
        expect(sentTexts())->toBe(['¿Qué imagen buscas? Escribe el tema, por ejemplo: aparato digestivo. Si quieres una hoja con texto e imagen, escribe: monografía de Benito Juárez.']);
    });

    it('does not search when the shop turned it off', function () {
        $this->business->update(['disabled_activities' => [Business::ACTIVITY_IMAGES]]);

        receive($this->business, ['type' => 'text', 'text' => ['body' => 'imagen del sistema solar']]);

        expect(pictureButtons())->toBe([])
            ->and(sentOf('interactive')[0]['interactive']['body']['text'])->toEndWith('También te ayudo con tus tareas: monografías, sopas de letras y crucigramas. Si vas a hacer una rifa, te armo la lista.');
    });

    it('sends a school sheet as soon as it is named, and adds it to the order', function () {
        $sheet = app(BankCurator::class)->addImage(photoJpeg(20, 160, 60, 900, 820), 'nutrición', 'illustration', "plato del buen comer\nplato del bien comer");

        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Plato del buen comer']]);
        expect(sentOf('interactive')[0]['interactive']['body']['text'])->toBe('Encontré esta de «Plato del buen comer». Si quieres ver otras, toca Ver más.')
            ->and(pictureButtons())->toBe([["img:b{$sheet->id}" => 'Quiero esta', 'img:more' => 'Ver más', 'img:sheet' => 'Monografía con texto']]);

        receive($this->business, ['type' => 'text', 'text' => ['body' => '2']]);
        expect(sentTexts())->toBe(['Solo te mandé una: escribe 1 para imprimirla, o toca Ver más.']);

        receive($this->business, ['type' => 'text', 'text' => ['body' => '1']]);
        expect(Order::with('files')->sole()->files)->toHaveCount(1)->and($sheet->uses()->count())->toBe(1);
    });

    it('asks what to look for, shows one picture and adds it to the order', function () {
        tapPicture($this->business, 'image');
        expect(sentTexts())->toBe(['¿Qué imagen buscas? Escribe el tema, por ejemplo: aparato digestivo. Si quieres una hoja con texto e imagen, escribe: monografía de Benito Juárez.']);

        receive($this->business, ['type' => 'text', 'text' => ['body' => 'aparato digestivo']]);
        expect(pictureButtons())->toBe([['img:p1001' => 'Quiero esta', 'img:more' => 'Ver más', 'img:sheet' => 'Monografía con texto']])
            ->and(sentOf('interactive')[0]['interactive']['footer']['text'])->toBe('Para buscar otra cosa, escribe: imagen de…')
            ->and(BankImage::pluck('source_id')->all())->toBe(['1001']);

        tapPicture($this->business, 'img:p1001');

        $order = Order::with('files')->sole();
        expect($order->status)->toBe(OrderStatus::Collecting)
            ->and($order->files->sole())->kind->toBe(OrderFileKind::Image)->original_name->toBe('aparato digestivo.jpg')->from_image_search->toBeTrue()
            ->and(BankImage::has('uses')->sole()->uses()->sole())->channel->toBe(Channel::WhatsApp)->words->toBe('aparato digestivo')->query->toBe('aparato digestivo')
            ->and(sentTexts()[1])->toBe('Listo, agregué la imagen 1 a tu pedido. Si quieres más, escribe sus números; si no, enseguida te digo cuánto cuesta.');
    });

    it('offers another search where there are no monographs', function () {
        $this->business->update(['disabled_activities' => [Business::ACTIVITY_TOPICS]]);
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'imagen del aparato digestivo']]);

        expect(array_keys(pictureButtons()[0]))->toBe(['img:p1001', 'img:more', 'img:new'])
            ->and(sentOf('interactive')[0]['interactive'])->not->toHaveKey('footer');
    });

    it('shows 3 more each time, numbered after the first, from one Pixabay call', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Necesito una imagen del aparato digestivo']]);
        tapPicture($this->business, 'img:more');

        expect(array_slice(pictureButtons(), 1))->toBe([
            ['img:p1002' => 'Quiero la 2'],
            ['img:p1003' => 'Quiero la 3'],
            ['img:p1004' => 'Quiero la 4', 'img:more' => 'Ver más', 'img:sheet' => 'Monografía con texto'],
        ])->and(sentOf('interactive')[3]['interactive']['body']['text'])->toBe('Imagen 4. Si quieres varias, escribe sus números, por ejemplo: 1 y 4, o 1-4 para todas.');

        receive($this->business, ['type' => 'text', 'text' => ['body' => '¿Tienes otras?']]);
        tapPicture($this->business, 'img:more');
        expect(array_map(array_key_first(...), array_slice(pictureButtons(), 4)))->toBe(['img:p1005', 'img:p1006', 'img:p1007', 'img:p1008']);

        tapPicture($this->business, 'img:more');
        expect(sentTexts())->toBe(['Ya no tengo más imágenes de «aparato digestivo». Escribe otras palabras para buscar algo distinto.'])
            ->and(CustomerSearch::query()->get(['kind', 'query'])->toArray())->toBe([['kind' => 'image', 'query' => 'aparato digestivo']])
            ->and(Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'pixabay.com/api'))->count())->toBe(1);
    });

    it('adds the picture of the button even after searching for something else', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'imagen del aparato digestivo']]);
        fakePixabay(0);
        app(BankCurator::class)->addImage(photoJpeg(20, 160, 60, 900, 820), 'mapa', 'illustration', 'mapa de México');
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'mapa de México']]);

        tapPicture($this->business, 'img:p1001');
        expect(Order::with('files')->sole()->files->sole()->original_name)->toBe('aparato digestivo.jpg')
            ->and(sentTexts())->toBe(['Listo, agregué esa imagen a tu pedido. Si quieres más, escribe sus números; si no, enseguida te digo cuánto cuesta.']);
    });

    it('starts with the one people choose the most, even if it repeats', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'imagen del aparato digestivo']]);
        tapPicture($this->business, 'img:more');
        tapPicture($this->business, 'img:p1003');
        $chosen = BankImage::firstWhere('source_id', '1003');

        foreach (range(1, 3) as $time) {
            receive($this->business, ['type' => 'text', 'text' => ['body' => 'un dibujo de aparato digestivo']]);
            expect(array_key_first(collect(pictureButtons())->last()))->toBe("img:b{$chosen->id}");
            tapPicture($this->business, "img:b{$chosen->id}");
        }
    });

    it('answers a repeated search from the bank, even when Pixabay is down', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'imagen del cuerpo por dentro']]);
        Cache::flush();
        config(['services.pixabay.key' => null]);
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Necesito un dibujo del cuerpo por dentro']]);

        expect(pictureButtons())->toHaveCount(2)
            ->and(array_key_first(pictureButtons()[1]))->toBe('img:b'.BankImage::sole()->id);
    });

    it('does not ask Pixabay again once enough were shown', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'imagen del cuerpo por dentro']]);
        tapPicture($this->business, 'img:more');
        tapPicture($this->business, 'img:more');
        Cache::flush();
        $asked = fn (): int => Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'pixabay.com'))->count();
        $before = $asked();
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'imagen del cuerpo por dentro']]);
        tapPicture($this->business, 'img:more');

        expect($asked())->toBe($before)->and(pictureButtons())->toHaveCount(11);
    });

    it('takes every image shown from "todas", without repeating the ones already taken', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'imagen de aparato digestivo']]);
        tapPicture($this->business, 'img:p1001');
        tapPicture($this->business, 'img:more');
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Las quiero todas']]);

        expect(Order::with('files')->sole()->files)->toHaveCount(4)
            ->and(sentTexts()[1])->toBe('Listo, agregué las imágenes 2, 3 y 4 a tu pedido. Si quieres más, escribe sus números; si no, enseguida te digo cuánto cuesta.');
    });

    it('takes several images written as numbers', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'imagen de aparato digestivo']]);
        tapPicture($this->business, 'img:more');
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'La 1 y la 3']]);

        expect(Order::with('files')->sole()->files)->toHaveCount(2)
            ->and(BankImage::has('uses')->pluck('source_id')->sort()->values()->all())->toBe(['1001', '1003'])
            ->and(sentTexts())->toBe(['Listo, agregué las imágenes 1 y 3 a tu pedido. Si quieres más, escribe sus números; si no, enseguida te digo cuánto cuesta.']);

        receive($this->business, ['type' => 'text', 'text' => ['body' => '9']]);
        expect(sentTexts()[1])->toBe('Escribe números del 1 al 4, por ejemplo: 1 y 2.');
    });

    it('takes a range of images', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'imagen de aparato digestivo']]);
        tapPicture($this->business, 'img:more');
        receive($this->business, ['type' => 'text', 'text' => ['body' => '1-4']]);

        expect(Order::with('files')->sole()->files)->toHaveCount(4)
            ->and(sentTexts())->toBe(['Listo, agregué las 4 imágenes a tu pedido. Si quieres más, escribe sus números; si no, enseguida te digo cuánto cuesta.']);
    });

    it('understands "otra" and "ver más"', function (string $text, bool $more) {
        expect(ImageSearchConversation::wantsMore($text))->toBe($more);
    })->with([['Ver más', true], ['otra', true], ['¿Tienes otras?', true], ['otra imagen', true], ['otra de volcanes', false], ['más copias', false], ['Hola', false]]);

    it('reads option numbers', function (string $text, ?array $numbers) {
        expect(ImageSearchConversation::numbers($text))->toBe($numbers);
    })->with([
        ['2 y 5', [2, 5]],
        ['1, 3, 4', [1, 3, 4]],
        ['la 6', [6]],
        ['quiero la 2', [2]],
        ['1-4', [1, 2, 3, 4]],
        ['1 – 4', [1, 2, 3, 4]],
        ['1 a 4', [1, 2, 3, 4]],
        ['de la 1 a la 3', [1, 2, 3]],
        ['del 1 al 3 y la 6', [1, 2, 3, 6]],
        ['a las 4', null],
        ['hola', null],
        ['10 copias', null],
    ]);

    it('leaves "quiero imprimir una imagen" to printing', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Quiero imprimir una imagen']]);

        expect(sentTexts())->toBe(['Va. Mándame tus archivos o tus fotos; puedes mandar varios seguidos. Cuando terminen de llegar te digo cuánto cuesta.']);
    });
});

describe('opening hours', function () {
    beforeEach(function () {
        fakeMeta();
        $this->business->update(['opening_hours' => [
            'mon' => ['09:00', '18:00'], 'tue' => ['09:00', '18:00'], 'wed' => ['09:00', '18:00'], 'thu' => ['09:00', '18:00'],
            'fri' => ['09:00', '18:00'], 'sat' => ['09:00', '14:00'], 'sun' => ['09:00', '16:00'],
        ]]);
    });

    it('says whether it is open and the hours', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => '¿A qué hora cierran?']]);

        expect(sentTexts())->toBe(["Sí, estamos abiertos; hoy cerramos a las 6 pm.\n\nNuestro horario: Lunes a viernes de 9 am a 6 pm, sábado de 9 am a 2 pm y domingo de 9 am a 4 pm."]);
    });

    it('says when it opens, and takes orders while closed', function () {
        $this->travelTo(Carbon::parse('2026-12-12 15:00', 'America/Mexico_City')); // Saturday after 2 pm.

        receive($this->business, ['type' => 'text', 'text' => ['body' => '¿Ya está abierto?']]);
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Quiero imprimir']]);

        expect(sentTexts())->toBe([
            "Ahorita estamos cerrados; abrimos mañana a las 9 am. Puedes mandarme tus archivos y te los tenemos listos.\n\nNuestro horario: Lunes a viernes de 9 am a 6 pm, sábado de 9 am a 2 pm y domingo de 9 am a 4 pm.",
            ProcessIncomingWhatsAppMessage::PRINT_REPLY.' Ahorita estamos cerrados; abrimos mañana a las 9 am y te lo tenemos listo.',
        ]);
    });

    it('mentions it in the greeting when closed for the day from the counter', function () {
        $this->business->closeToday();

        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Hola']]);

        Http::assertSent(fn (Request $request): bool => ($request['type'] ?? null) === 'interactive'
            && str_contains($request['interactive']['body']['text'], 'Ahorita estamos cerrados; abrimos mañana a las 9 am, pero puedes mandarme tus archivos y te los tenemos listos.'));
    });
});

it('says "de nada" when thanked instead of greeting again', function () {
    fakeMeta();

    receive($this->business, ['type' => 'text', 'text' => ['body' => 'Gracias']]);

    expect(sentTexts())->toBe([ProcessIncomingWhatsAppMessage::THANKS_REPLY]);
});

it('tells a thank-you apart from a request', function (string $text, bool $thanks) {
    expect(ProcessIncomingWhatsAppMessage::isThanks($text))->toBe($thanks);
})->with([
    ['Gracias', true],
    ['Muchas gracias!!', true],
    ['ok gracias', true],
    ['Muchas gracias, bye', true],
    ['👍', true],
    ['🙏🏻', true],
    ['Gracias, ¿cuánto es?', false],
    ['gracias quiero imprimir otro', false],
    ['Hola', false],
]);

describe('monographs', function () {
    beforeEach(function () {
        fakeMeta();
        fakeWikipedia();
    });

    it('lays out a sheet from Wikipedia and adds it to the order', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Me hace una monografía de Benito Juárez?']]);

        $file = Order::sole()->files->sole();
        expect($file->original_name)->toBe('Monografía Benito Juárez.pdf')
            ->and($file->pages)->toBe(1)
            ->and(sentTexts())->toBe(['Te armé una hoja de «Benito Juárez» con texto de Wikipedia y su imagen. Enseguida te mando cómo queda y cuánto cuesta.']);
        Queue::assertPushed(SummarizeOrder::class);
        expect(CustomerSearch::query()->get(['kind', 'query'])->toArray())->toBe([['kind' => 'topic', 'query' => 'Benito Juárez']]);
    });

    it('makes one from the image search list', function () {
        config(['services.pixabay.key' => 'test-key']);
        fakePixabay(2);
        Http::fake([GRAPH.'/100200300/media' => Http::response(['id' => 'media-sheet'])]);
        Sleep::fake();

        receive($this->business, ['type' => 'interactive', 'interactive' => ['type' => 'button_reply', 'button_reply' => ['id' => 'image', 'title' => 'Buscar imagen']]]);
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Benito Juárez']]);
        receive($this->business, ['type' => 'interactive', 'interactive' => ['type' => 'list_reply', 'list_reply' => ['id' => 'img:sheet', 'title' => 'Monografía con texto']]]);

        expect(Order::sole()->files->sole()->original_name)->toBe('Monografía Benito Juárez.pdf');
    });
});

it('does not say a topic was not found when Wikipedia is busy', function () {
    fakeMeta();
    Sleep::fake();
    Http::fake(['es.wikipedia.org/*' => Http::response('Too many requests', 429)]);

    receive($this->business, ['type' => 'text', 'text' => ['body' => 'biografía de Frida Kahlo']]);

    expect(sentTexts())->toBe(['Ahorita no pude buscar «Frida Kahlo». Vuelve a escribírmelo en unos minutos, por favor.'])
        ->and(Order::count())->toBe(0);
    expect(Http::recorded(fn (Request $request): bool => str_contains($request->url(), 'wikipedia.org')))->toHaveCount(4);
});

it('says so when Wikipedia has nothing for the monograph', function () {
    fakeMeta();
    fakeWikipedia(found: false);

    receive($this->business, ['type' => 'text', 'text' => ['body' => 'biografía de Fulanito Pérez']]);

    expect(sentTexts())->toBe(['No encontré información de «Fulanito Pérez». Escribe el tema de otra forma, por ejemplo: monografía de Benito Juárez.'])
        ->and(Order::count())->toBe(0);
});

describe('word searches and crosswords', function () {
    beforeEach(fn () => fakeMeta());

    /**
     * The customer taps a button or a list option.
     */
    function tapOption(Business $business, string $id, string $kind = 'button_reply'): void
    {
        receive($business, ['type' => 'interactive', 'interactive' => ['type' => $kind, $kind => ['id' => $id, 'title' => $id]]]);
    }

    it('asks the level and the answers, then adds the sheets to the order', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Una sopa de letras de los planetas porfa']]);

        $level = sentOf('interactive')[0]['interactive'];
        expect($level['body']['text'])->toStartWith('Sopa de letras de «Sistema solar». ¿Fácil o difícil?')
            ->and(array_column($level['action']['buttons'], 'reply'))->toBe([['id' => 'pz:l:easy', 'title' => 'Fácil'], ['id' => 'pz:l:hard', 'title' => 'Difícil']]);

        receive($this->business, ['type' => 'text', 'text' => ['body' => 'difícil']]);
        $answers = sentOf('interactive')[1]['interactive'];
        expect($answers['body']['text'])->toBe('¿También quieres la hoja de respuestas? Es una hoja más ($1).');

        tapOption($this->business, 'pz:a:1');

        $files = Order::sole()->files;
        expect($files->pluck('original_name')->all())->toBe(['Sopa de letras Sistema solar.pdf', 'Sopa de letras Sistema solar (respuestas).pdf'])
            ->and($files->pluck('pages')->all())->toBe([1, 1])
            ->and(sentTexts())->toBe(['Listo, te armé la sopa de letras de «Sistema solar» y su hoja de respuestas. Enseguida te mando cómo queda y cuánto cuesta.'])
            ->and(CustomerSearch::query()->pluck('query', 'kind')->all())->toBe(['wordsearch' => 'Sistema solar']);
        Queue::assertPushed(SummarizeOrder::class);
    });

    it('starts from the activities list and offers the topics', function () {
        tapOption($this->business, 'act:crossword', 'list_reply');

        $topics = sentOf('interactive')[0]['interactive'];
        expect($topics['body']['text'])->toBe('¿De qué tema quieres tu crucigrama? Elige uno o escríbelo, por ejemplo: animales.')
            ->and(array_column($topics['action']['sections'][0]['rows'], 'id'))->toContain('pz:t:animales', 'pz:all');

        tapOption($this->business, 'pz:t:frutas', 'list_reply');
        tapOption($this->business, 'pz:l:easy');
        tapOption($this->business, 'pz:a:0');

        expect(Order::sole()->files->pluck('original_name')->all())->toBe(['Crucigrama Frutas.pdf'])
            ->and(sentTexts())->toBe(['Listo, te armé el crucigrama de «Frutas». Enseguida te mando cómo queda y cuánto cuesta.']);
    });

    it('offers its topics when it does not have the one asked, and lets go at the second', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'crucigrama de física cuántica']]);
        expect(sentOf('interactive')[0]['interactive']['body']['text'])->toBe('Todavía no tengo ese tema. Elige uno de estos o escribe otro.');

        receive($this->business, ['type' => 'text', 'text' => ['body' => 'de química']]);
        // Not a topic either: the bot greets instead of insisting.
        expect(sentOf('interactive')[1]['interactive']['body']['text'])->toStartWith('Hola, soy el asistente de Papelería Gabbana.')
            ->and(CustomerSearch::query()->pluck('query')->all())->toBe(['física cuántica', 'de química'])
            ->and(Order::count())->toBe(0);
    });

    it('makes a preschool crossword with big squares and the words to place', function () {
        receive($this->business, ['type' => 'text', 'text' => ['body' => 'crucigrama de animales']]);

        $levels = sentOf('interactive')[0]['interactive'];
        expect($levels['body']['text'])->toStartWith('Crucigrama de «Animales». ¿Qué nivel?')
            ->and(array_column(array_column($levels['action']['buttons'], 'reply'), 'title'))->toBe(['Preescolar', 'Fácil', 'Difícil']);

        receive($this->business, ['type' => 'text', 'text' => ['body' => 'preescolar']]);
        tapOption($this->business, 'pz:a:0');

        expect(Order::sole()->files->sole()->original_name)->toBe('Crucigrama Animales.pdf');
    });

    it('lists every topic when asked', function () {
        tapOption($this->business, 'act:wordsearch', 'list_reply');
        tapOption($this->business, 'pz:all', 'list_reply');

        expect(sentTexts()[0])->toStartWith("Estos son los temas que tengo:\n\n• Animales\n")
            ->toEndWith('Escribe el que quieras.');

        receive($this->business, ['type' => 'text', 'text' => ['body' => 'Navidad']]);
        expect(sentOf('interactive')[1]['interactive']['body']['text'])->toStartWith('Sopa de letras de «Navidad».');
    });

    it('does not make them when the shop turned them off', function () {
        $this->business->update(['disabled_activities' => [Business::ACTIVITY_WORD_SEARCH, Business::ACTIVITY_CROSSWORD]]);

        receive($this->business, ['type' => 'text', 'text' => ['body' => 'sopa de letras de animales']]);
        tapOption($this->business, 'act:wordsearch', 'list_reply');

        expect(sentOf('interactive')[0]['interactive']['body']['text'])->toStartWith('Hola, soy el asistente')
            ->and(sentTexts())->toBe(['Esa opción ya no está disponible. Si quieres imprimir, mándame tus archivos o tus fotos.'])
            ->and(Order::count())->toBe(0);
    });
});

describe('raffle lists', function () {
    beforeEach(function () {
        fakeMeta([
            'media-1' => ['mime' => 'image/jpeg', 'body' => photoJpeg(200, 90, 20, 1600, 900)],
            'media-2' => ['mime' => 'image/jpeg', 'body' => photoJpeg(20, 90, 200, 600, 900)],
            'media-pdf' => ['mime' => 'application/pdf', 'body' => $this->pdf],
        ]);
        $this->say = fn (string $text) => receive($this->business, ['type' => 'text', 'text' => ['body' => $text]]);
        $this->lastQuestion = fn (): string => (string) collect([...sentOf('interactive')])->last()['interactive']['body']['text'];
    });

    /** The delayed question after the last photo. */
    function photosStopped(): void
    {
        $job = Queue::pushed(AskAboutRafflePhotos::class)->last();
        app()->call([$job, 'handle']);
    }

    it('asks one thing at a time and adds the sheets to the order', function () {
        ($this->say)('Buenas, quiero una lista de rifa');
        expect(sentTexts())->toBe(['Te armo la lista de números de tu rifa, lista para apuntar nombres. ¿Qué se rifa? Por ejemplo: Canasta básica.']);

        ($this->say)('una canasta básica');
        ($this->say)('ayudemos a Carmen Nayeli Hernández');
        ($this->say)('$50 pesos');
        expect(($this->lastQuestion)())->toBe('¿Cuántos números van a ser? Elige o escribe la cantidad.');
        tapOption($this->business, 'rf:numbers:150', 'list_reply');
        expect(($this->lastQuestion)())->toStartWith('Mándame la foto del premio.');

        receive($this->business, ['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/jpeg']]);
        receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-2', 'mime_type' => 'image/jpeg', 'filename' => 'premio.jpg']]);
        expect(Order::count())->toBe(0); // They go on the sheet, not in the order.
        photosStopped();
        expect(($this->lastQuestion)())->toBe('Ya tengo 2 fotos. ¿Armo la lista?');

        tapOption($this->business, 'rf:make:1');
        $file = Order::sole()->files->sole();
        expect($file->original_name)->toBe('Rifa Canasta basica.pdf')
            ->and($file->pages)->toBe(5)
            ->and(last(sentTexts()))->toBe('Listo, te armé la lista de tu rifa «Canasta básica» con 150 números en 5 hojas. Enseguida te mando cómo queda y cuánto cuesta.')
            ->and(Storage::disk(config('printing.disk'))->allFiles('raffles'))->toBe([]);

        $pdf = tempnam(sys_get_temp_dir(), 'raffle');
        file_put_contents($pdf, Storage::disk(config('printing.disk'))->get($file->path));
        $text = Process::run(['pdftotext', '-layout', $pdf, '-'])->output();
        expect($text)->toContain('Rifa con causa "Canasta básica"')->toContain('Ayudemos a Carmen Nayeli Hernández')
            ->toContain('Costo del boleto $50 pesos')->toContain('Número telefónico')->toContain('Hecho en Papelería Gabbana')->toContain('150');
    });

    it('makes it without a cause, a price or photos', function () {
        ($this->say)('lista de rifa de un pastel');
        tapOption($this->business, 'rf:cause:none');
        ($this->say)('lo que gusten dar');
        tapOption($this->business, 'rf:price:none');
        ($this->say)('del 1 al 100');
        ($this->say)('sin foto');

        expect(Order::sole()->files->sole())->original_name->toBe('Rifa Pastel.pdf')->pages->toBe(2);
    });

    it('takes a photo sent early and repeats the question', function () {
        tapOption($this->business, 'act:raffle', 'list_reply');
        receive($this->business, ['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/jpeg']]);
        photosStopped();
        expect(last(sentTexts()))->toBe('Ya tengo la foto. ¿Qué se rifa? Por ejemplo: Canasta básica.');

        // A PDF is something to print, not the prize.
        receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-pdf', 'mime_type' => 'application/pdf', 'filename' => 'tarea.pdf']]);
        expect(Order::sole()->files->sole()->original_name)->toBe('tarea.pdf');
    });

    it('can be cancelled, and gives way to other requests', function () {
        ($this->say)('rifa');
        ($this->say)('cancelar');
        expect(last(sentTexts()))->toStartWith('Va, ya no hago la lista de rifa.');

        ($this->say)('rifa');
        ($this->say)('sopa de letras de animales');
        expect(($this->lastQuestion)())->toStartWith('Sopa de letras de «Animales».');
    });

    it('leaves the questions of an order first, unless it was started after them', function () {
        receive($this->business, ['type' => 'document', 'document' => ['id' => 'media-pdf', 'mime_type' => 'application/pdf', 'filename' => 'tarea.pdf']]);
        ($this->say)('lista de rifa');
        $order = Order::sole();
        $order->update(['status' => OrderStatus::Quoting]);
        receive($this->business, ['type' => 'image', 'image' => ['id' => 'media-1', 'mime_type' => 'image/jpeg']]);
        expect($order->files()->count())->toBe(2);

        $order->update(['status' => OrderStatus::Quoting]);
        tapOption($this->business, 'act:raffle', 'list_reply');
        ($this->say)('Canasta');
        expect(($this->lastQuestion)())->toStartWith('¿A quién van a ayudar con la rifa?');
    });

    it('is not offered when the shop turned it off', function () {
        $this->business->update(['disabled_activities' => [Business::ACTIVITY_RAFFLE]]);
        ($this->say)('lista de rifa');

        expect(($this->lastQuestion)())->toStartWith('Hola, soy el asistente')->not->toContain('rifa');
    });
});

it('understands what raffle is asked for', function (string $text, ?array $asked) {
    expect(RaffleConversation::asksForRaffle($text))->toBe($asked);
})->with([
    ['Quiero hacer una rifa', ['prize' => null]],
    ['lista para rifa de una canasta básica 🎁', ['prize' => 'Canasta básica']],
    ['rifa con causa de "Postre a elegir"', ['prize' => 'Postre a elegir']],
    ['una rifa de 100 números', ['prize' => null]],
    ['imagen de una rifa', null],
    ['tarifas de impresión', null],
]);

it('understands what puzzle and topic are asked for', function (string $text, ?array $asked) {
    expect(PuzzleConversation::asksForPuzzle($text))->toBe($asked);
})->with([
    ['Sopa de letras de animales', ['kind' => 'wordsearch', 'topic' => 'animales']],
    ['me haces un crucigrama sobre el cuerpo humano?', ['kind' => 'crossword', 'topic' => 'cuerpo humano']],
    ['sopa de letras', ['kind' => 'wordsearch', 'topic' => null]],
    ['Crucigramas', ['kind' => 'crossword', 'topic' => null]],
    ['quiero sopa de pasta', null],
]);
