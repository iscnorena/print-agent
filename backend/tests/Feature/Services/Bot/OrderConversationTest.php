<?php

use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Enums\OrderStep;
use App\Enums\PrintJobStatus;
use App\Jobs\SummarizeOrder;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\WhatsAppMessage;
use App\Services\Bot\OrderConversation;
use App\Services\Documents\PdfTools;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    // A Wednesday at 11 am, with the shop open.
    $this->travelTo(Carbon::parse('2026-12-09 11:00', 'America/Mexico_City'));
    config(['whatsapp.base_url' => 'https://graph.facebook.com', 'whatsapp.api_version' => 'v25.0', 'whatsapp.collect_seconds' => 15]);
    Storage::fake(config('printing.disk'));
    Http::fake([
        '*/media' => Http::response(['id' => 'media-preview']),
        '*' => fn () => Http::response(['messages' => [['id' => 'wamid.'.fake()->uuid()]]]),
    ]);

    $this->business = Business::factory()->create(['name' => 'Papelería Gabbana', 'whatsapp_phone_number_id' => '100200300']);
    $this->location = Location::factory()->create(['business_id' => $this->business->id]);
    $this->printer = Printer::factory()->create(['location_id' => $this->location->id, 'supports_color' => true]);
    $this->customer = Customer::factory()->create(['business_id' => $this->business->id, 'phone' => '7441234567', 'wa_id' => '5217441234567']);
});

/**
 * An order whose files arrived a while ago, like the webhook leaves it.
 *
 * @param  list<float>|null  $pdfColor  color share per page of one PDF, or none
 */
function orderWithFiles(int $grayPhotos = 0, ?array $pdfColor = [1, 0.3, 0]): Order
{
    $order = Order::factory()->create([
        'business_id' => test()->business->id,
        'location_id' => test()->location->id,
        'customer_id' => test()->customer->id,
        'last_file_at' => now()->subSeconds(30),
    ]);
    $disk = Storage::disk(config('printing.disk'));

    if ($pdfColor !== null) {
        $disk->put($order->storageDir().'/tarea.pdf', pdfWithColor($pdfColor));
        $order->files()->create([
            'kind' => OrderFileKind::Pdf, 'original_name' => 'tarea.pdf', 'mime' => 'application/pdf', 'size_bytes' => 1,
            'path' => $order->storageDir().'/tarea.pdf', 'pages' => count($pdfColor),
            'page_color_areas' => app(PdfTools::class)->colorAreas($disk->path($order->storageDir().'/tarea.pdf')),
        ]);
    }

    foreach (range(1, $grayPhotos) as $i) {
        if ($grayPhotos === 0) {
            break;
        }
        $disk->put($order->storageDir()."/foto{$i}.jpg", photoJpeg(120, 120, 120));
        $order->files()->create(['kind' => OrderFileKind::Image, 'mime' => 'image/jpeg', 'size_bytes' => 1, 'path' => $order->storageDir()."/foto{$i}.jpg", 'pages' => 1]);
    }

    // The customer wrote recently, so the bot may answer freely.
    WhatsAppMessage::create([
        'business_id' => test()->business->id, 'customer_id' => test()->customer->id, 'wa_message_id' => 'wamid.in.'.fake()->uuid(),
        'direction' => 'in', 'type' => 'document', 'status' => 'processed',
    ]);

    return $order;
}

function reply(Order $order, string $input): Order
{
    $order = $order->fresh(['files', 'business', 'customer', 'location']);
    app(OrderConversation::class)->handle($order, $input);

    return $order->fresh();
}

/**
 * The messages the bot sent, oldest first.
 *
 * @return list<array<string, mixed>>
 */
function botMessages(): array
{
    return Http::recorded()
        ->map(fn (array $pair): Request => $pair[0])
        ->filter(fn (Request $request): bool => str_ends_with($request->url(), '/messages') && isset($request['type']))
        ->map(fn (Request $request): array => $request->data())
        ->values()
        ->all();
}

function lastBotMessage(): array
{
    return collect(botMessages())->last();
}

it('goes from the files to a confirmed order with a folio', function () {
    $order = orderWithFiles(grayPhotos: 3);

    SummarizeOrder::dispatchSync($order->id);

    [$received, $sheets] = botMessages();
    expect($received['text']['body'])->toBe("Recibí 4 archivos para un solo pedido:\n• tarea.pdf\n• 3 fotos")
        ->and($sheets['interactive']['type'])->toBe('list')
        ->and($sheets['interactive']['body']['text'])->toBe('¿Cuántas fotos quieres por hoja?')
        ->and(collect($sheets['interactive']['action']['sections'][0]['rows'])->pluck('id')->all())
        ->toBe(['sheet:1', 'sheet:2', 'sheet:4', 'sheet:6', 'sheet:9', 'sheet:10', 'sheet:other']);

    $order = reply($order, 'sheet:4');
    expect($order->images_per_sheet)->toBe(4)
        ->and(lastBotMessage()['interactive']['body']['text'])->toBe('¿En blanco y negro o a color?');

    $order = reply($order, 'color:1');
    expect(lastBotMessage()['interactive']['body']['text'])->toBe('¿Cuántas copias quieres?');

    $order = reply($order, 'copies:2');
    $review = lastBotMessage()['interactive'];

    // tarea.pdf: full color $7 + half color $5 + black text $1, two copies. The 3 photos twice
    // each (6, different photos so no filling) on 2 gray sheets at $1, printed once.
    expect($order->step)->toBe(OrderStep::Review)
        ->and((float) $order->total)->toBe(28.0)
        ->and($review['header'])->toBe(['type' => 'image', 'image' => ['id' => 'media-preview']])
        ->and($review['body']['text'])->toBe(
            "• tarea.pdf · 3 págs. (1 color, 1 media hoja color, 1 B/N) — \$26\n".
            "• 3 fotos × 2, 4 por hoja · 2 págs. — \$2\n".
            "Color · 2 copias\n\n*Total: \$28*"
        )
        ->and(collect($review['action']['buttons'])->pluck('reply.id')->all())->toBe(['review:confirm', 'review:change', 'review:cancel']);
    Http::assertSent(fn (Request $request) => str_ends_with($request->url(), '/100200300/media'));

    $order = reply($order, 'review:confirm');

    expect($order)
        ->status->toBe(OrderStatus::Confirmed)
        ->folio->toBe("{$order->id}-4567")
        ->and(lastBotMessage()['text']['body'])
        ->toBe("Listo. Tu folio es *{$order->id}-4567*. Tu pedido está guardado; se imprime cuando pases a Papelería Gabbana.");

    // The black-text page prints apart, in grayscale; photos have no color either.
    $jobs = PrintJob::where('order_id', $order->id)->orderBy('id')->get();
    expect($jobs->map(fn (PrintJob $job) => [$job->original_name, $job->page_range, $job->color, (float) $job->price, $job->copies, $job->status])->all())
        ->toBe([
            ['tarea.pdf', '1-2', true, 24.0, 2, PrintJobStatus::Ready],
            ['tarea.pdf', '3', false, 2.0, 2, PrintJobStatus::Ready],
            ['3 fotos × 2, 4 por hoja', null, false, 2.0, 1, PrintJobStatus::Ready],
        ])
        ->and($jobs->pluck('folio')->filter()->all())->toBe([]);
    $jobs->each(fn (PrintJob $job) => Storage::disk(config('printing.disk'))->assertExists($job->pdf_path));
});

it('understands typed answers too', function () {
    $order = orderWithFiles();
    SummarizeOrder::dispatchSync($order->id);

    $order = reply($order, 'A color');
    $order = reply($order, '3');
    expect($order)->color->toBeTrue()->copies->toBe(3)->step->toBe(OrderStep::Review);

    $order = reply($order, 'Sí');
    expect($order->status)->toBe(OrderStatus::Confirmed);
});

it('reads "blanco y negro" typed as black and white', function (string $typed) {
    $order = orderWithFiles();
    SummarizeOrder::dispatchSync($order->id);

    expect(reply($order, $typed)->color)->toBeFalse();
})->with(['Blanco y negro', 'b/n', 'En negro']);

it('asks again when the answer makes no sense', function () {
    $order = orderWithFiles();
    SummarizeOrder::dispatchSync($order->id);
    $order = reply($order, 'color:0');

    $order = reply($order, '500');

    expect($order->copies)->toBeNull()
        ->and(lastBotMessage()['text']['body'])->toBe('Escribe cuántas copias quieres, del 1 al 100.');
});

it('lets the customer pick any number of photos per sheet', function () {
    $order = orderWithFiles(grayPhotos: 2, pdfColor: null);
    SummarizeOrder::dispatchSync($order->id);

    $order = reply($order, 'sheet:other');
    expect(lastBotMessage()['text']['body'])->toBe('Escribe cuántas fotos quieres por hoja, del 1 al 20.');

    $order = reply($order, '16');
    expect($order->images_per_sheet)->toBe(16)->and($order->step)->toBe(OrderStep::Color);
});

it('asks how many of each photo for invitations, and puts them on the sheets', function () {
    $order = orderWithFiles(grayPhotos: 1, pdfColor: null);
    SummarizeOrder::dispatchSync($order->id);

    $order = reply($order, 'sheet:4');
    $order = reply($order, 'color:0');
    expect(lastBotMessage()['interactive']['body']['text'])->toBe('¿Cuántas quieres de cada foto? Por ejemplo, 10 invitaciones.');

    $order = reply($order, 'copies:other');
    expect(lastBotMessage()['text']['body'])->toBe('Escribe cuántas quieres de cada foto, del 1 al 100.');

    $order = reply($order, '10');

    // 10 at 4 per sheet: 3 gray sheets at $1, printed once.
    expect((float) $order->total)->toBe(3.0)
        ->and(lastBotMessage()['interactive']['body']['text'])->toStartWith("• 1 foto × 10, 4 por hoja · 3 págs. — \$3\n");
});

it('does not ask about color when the business cannot print it', function () {
    $this->printer->update(['supports_color' => false]);
    $order = orderWithFiles();

    SummarizeOrder::dispatchSync($order->id);

    expect($order->fresh())->color->toBeFalse()->step->toBe(OrderStep::Copies);
});

it('charges black and white orders the same for every page', function () {
    $order = orderWithFiles();
    SummarizeOrder::dispatchSync($order->id);
    reply($order, 'color:0');
    $order = reply($order, 'copies:1');

    expect((float) $order->total)->toBe(3.0);
});

it('changes an answer and notes special paper', function () {
    $order = orderWithFiles();
    SummarizeOrder::dispatchSync($order->id);
    reply($order, 'color:1');
    reply($order, 'copies:1');

    $order = reply($order, 'review:change');
    expect(collect(lastBotMessage()['interactive']['action']['sections'][0]['rows'])->pluck('id')->all())
        ->toBe(['change:color', 'change:copies', 'change:paper', 'change:back']);

    reply($order, 'change:paper');
    $order = reply($order, 'paper:opalina');
    expect($order->paper_note)->toBe('Opalina')
        ->and(lastBotMessage()['interactive']['body']['text'])->toContain('Papel: Opalina (se cobra aparte en la papelería)');

    reply($order, 'review:change');
    reply($order, 'change:copies');
    $order = reply($order, 'copies:2');
    expect($order->copies)->toBe(2)->and((float) $order->total)->toBe(26.0);

    $order = reply($order, 'review:confirm');
    expect(lastBotMessage()['text']['body'])->toEndWith('pases a Papelería Gabbana. El papel Opalina se cobra aparte.');
});

it('cancels and deletes the files', function () {
    $order = orderWithFiles(grayPhotos: 1);
    SummarizeOrder::dispatchSync($order->id);

    $order = reply($order, 'Cancelar');

    expect($order->status)->toBe(OrderStatus::Cancelled)
        ->and(lastBotMessage()['text']['body'])->toBe('Cancelé tu pedido. Cuando quieras imprimir algo, mándame tus archivos.')
        ->and(Storage::disk(config('printing.disk'))->allFiles($order->storageDir()))->toBe([]);
});

it('queues right away when the location prints automatically', function () {
    $this->location->update(['print_mode' => 'auto']);
    $order = orderWithFiles();
    SummarizeOrder::dispatchSync($order->id);
    reply($order, 'color:0');
    reply($order, 'copies:1');

    $order = reply($order, 'review:confirm');

    expect(PrintJob::where('order_id', $order->id)->pluck('status')->unique()->all())->toBe([PrintJobStatus::Queued])
        ->and(lastBotMessage()['text']['body'])->toBe("Listo. Tu folio es *{$order->id}-4567*. Ya lo estamos imprimiendo; total \$3.");
});

it('warns before confirming when a photo would print blurry, and not otherwise', function (int $width, int $height, string $perSheet, ?string $warning) {
    $order = orderWithFiles(grayPhotos: 1, pdfColor: null);
    $order->files()->update(['width' => $width, 'height' => $height]);
    SummarizeOrder::dispatchSync($order->id);

    $order = reply($order, $perSheet);
    $order = reply($order, 'color:0');
    reply($order, 'copies:1');

    $text = lastBotMessage()['interactive']['body']['text'];
    $warning === null
        ? expect($text)->not->toContain('⚠️')
        : expect($text)->toContain($warning)->toContain('manda tus fotos como documento');
})->with([
    'small picture on a whole sheet' => [640, 480, 'sheet:1', '⚠️ Tu foto tiene poca resolución para hoja completa y puede salir borrosa.'],
    'small picture 9 per sheet' => [640, 480, 'sheet:9', null],
    'WhatsApp photo on a whole sheet' => [1600, 1200, 'sheet:1', null],
    'tiny picture 2 per sheet' => [300, 300, 'sheet:2', '⚠️ Tu foto tiene poca resolución para 2 por hoja'],
]);
