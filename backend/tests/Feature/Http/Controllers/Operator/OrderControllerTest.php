<?php

use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Enums\PrintJobStatus;
use App\Enums\ReprintReason;
use App\Models\Business;
use App\Models\Customer;
use App\Models\Location;
use App\Models\Order;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\PrintJobService;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake(config('printing.disk'));
    $this->business = onBusiness(Business::factory()->create());
    $this->location = Location::factory()->create(['business_id' => $this->business->id]);
    $this->printer = Printer::factory()->create(['location_id' => $this->location->id]);
    $this->operator = User::factory()->create(['business_id' => $this->business->id]);
});

/**
 * A WhatsApp order confirmed by the customer, waiting at the counter: one PDF
 * (color job + gray job) and, optionally, photos.
 */
function confirmedOrder(int $photos = 0, ?Business $business = null): Order
{
    $business ??= test()->business;
    $location = $business->is(test()->business) ? test()->location : Location::factory()->create(['business_id' => $business->id]);
    $customer = Customer::factory()->create(['business_id' => $business->id, 'phone' => '7441234567', 'profile_name' => 'Ana']);
    $order = Order::factory()->create([
        'business_id' => $business->id, 'location_id' => $location->id, 'customer_id' => $customer->id,
        'status' => OrderStatus::Confirmed, 'color' => true, 'copies' => 1, 'total' => 28, 'confirmed_at' => now(),
    ]);
    $order->update(['folio' => "{$order->id}-4567"]);
    $disk = Storage::disk(config('printing.disk'));

    $disk->put($order->storageDir().'/a1.pdf', '%PDF-tarea');
    $order->files()->create(['kind' => OrderFileKind::Pdf, 'original_name' => 'Tarea de inglés.pdf', 'mime' => 'application/pdf', 'size_bytes' => 10, 'path' => $order->storageDir().'/a1.pdf', 'pages' => 2, 'page_color_areas' => [1.0, 0.0]]);
    foreach (range(1, $photos) as $i) {
        if ($photos === 0) {
            break;
        }
        $disk->put($order->storageDir()."/p{$i}.jpg", 'jpg');
        $order->files()->create(['kind' => OrderFileKind::Image, 'mime' => 'image/jpeg', 'size_bytes' => 3, 'path' => $order->storageDir()."/p{$i}.jpg", 'pages' => 1]);
    }
    if ($photos > 0) {
        $order->update(['images_per_sheet' => 4, 'images_pdf_path' => $order->storageDir().'/fotos-4-por-hoja.pdf']);
        $disk->put($order->images_pdf_path, '%PDF-fotos');
    }

    $service = app(PrintJobService::class);
    $order->load(['location', 'customer']);
    $service->submitForOrder($order, $order->storageDir().'/a1.pdf', 'Tarea de inglés.pdf', 2, true, 7)->update(['page_range' => '1']);
    $service->submitForOrder($order, $order->storageDir().'/a1.pdf', 'Tarea de inglés.pdf', 2, false, 1)->update(['page_range' => '2']);

    return $order->fresh();
}

function printEverything(Order $order): void
{
    $service = app(PrintJobService::class);
    foreach ($order->printJobs()->get() as $job) {
        if ($job->status === PrintJobStatus::Ready) {
            $service->queue($job);
        }
        $service->transition($job, PrintJobStatus::Printing);
        $service->transition($job, PrintJobStatus::Printed);
    }
}

it('shows a WhatsApp order waiting with its total, apart from web jobs', function () {
    $order = confirmedOrder(photos: 3);

    $this->actingAs($this->operator)
        ->get(route('operator.print-jobs.index'))
        ->assertOk()
        ->assertSee("#{$order->folio}")
        ->assertSee('Folio · WhatsApp')
        ->assertSee('Tarea de inglés.pdf · 3 fotos')
        ->assertSee('Color · 1 copia · 4 fotos por hoja')
        ->assertSee('$28')
        ->assertSee('Cobrar e imprimir')
        ->assertSee(route('operator.orders.download', $order), false)
        ->assertSee('1 esperando');
});

it('charges the quoted total and sends every job to the printer', function () {
    $order = confirmedOrder();

    $this->actingAs($this->operator)
        ->post(route('operator.orders.charge', $order), ['amount' => '28'])
        ->assertRedirect(route('operator.print-jobs.index'))
        ->assertSessionHas('status', "Folio #{$order->folio} cobrado (\$28) y enviado a imprimir.");

    expect($order->fresh())->charged_total->toBeNull()->paid_at->not->toBeNull()
        ->and($order->printJobs()->pluck('status')->unique()->all())->toBe([PrintJobStatus::Queued])
        ->and($order->printJobs()->whereNull('paid_at')->count())->toBe(0);
});

it('keeps an adjusted total apart from the quote', function () {
    $order = confirmedOrder();

    $this->actingAs($this->operator)->post(route('operator.orders.charge', $order), ['amount' => '$25.50']);

    expect($order->fresh())->total->toBe('28.00')->charged_total->toBe('25.50')
        ->and($order->fresh()->amountToCharge())->toBe(25.5);
});

it('does not charge an order twice', function () {
    $order = confirmedOrder();
    $this->actingAs($this->operator)->post(route('operator.orders.charge', $order), ['amount' => '28']);

    $this->actingAs($this->operator)
        ->post(route('operator.orders.charge', $order), ['amount' => '28'])
        ->assertSessionHasErrors(['order' => "El folio #{$order->folio} ya no está esperando para imprimirse."], errorBag: 'queue');
});

it('asks for a valid amount', function () {
    $order = confirmedOrder();

    $this->actingAs($this->operator)
        ->post(route('operator.orders.charge', $order), ['amount' => 'veinte'])
        ->assertSessionHasErrors(['amount' => 'Escribe el total a cobrar en pesos, por ejemplo 24 o 24.50.'], errorBag: 'queue');

    expect($order->printJobs()->where('status', PrintJobStatus::Queued)->count())->toBe(0);
});

it('downloads a single file as the customer sent it', function () {
    $order = confirmedOrder();

    $response = $this->actingAs($this->operator)->get(route('operator.orders.download', $order));

    $response->assertOk()->assertDownload('1-Tarea de ingles.pdf');
    expect(file_get_contents($response->baseResponse->getFile()->getPathname()))->toBe('%PDF-tarea');
});

it('downloads several files as a ZIP, with the photo sheets', function () {
    $order = confirmedOrder(photos: 2);

    $response = $this->actingAs($this->operator)->get(route('operator.orders.download', $order));
    $response->assertOk()->assertDownload("pedido-{$order->folio}.zip");

    $zip = new ZipArchive;
    $zip->open($response->baseResponse->getFile()->getPathname());
    $names = array_map(fn (int $i) => $zip->getNameIndex($i), range(0, $zip->numFiles - 1));
    expect($names)->toBe(['1-Tarea de ingles.pdf', 'foto-2.jpg', 'foto-3.jpg', 'fotos-4-por-hoja.pdf']);
});

it('says when the files were already deleted', function () {
    $order = confirmedOrder();
    $order->update(['files_deleted_at' => now()]);

    $this->actingAs($this->operator)
        ->get(route('operator.orders.download', $order))
        ->assertSessionHasErrors(['order' => "Los archivos del folio #{$order->folio} ya se borraron."], errorBag: 'queue');
});

it('never shows another business\'s order', function (string $method, string $route) {
    $order = confirmedOrder(business: Business::factory()->create());

    $this->actingAs($this->operator)->call($method, route($route, $order), ['amount' => '1', 'reason' => 'jam'])->assertNotFound();
})->with([
    'download' => ['GET', 'operator.orders.download'],
    'charge' => ['POST', 'operator.orders.charge'],
    'reprint' => ['POST', 'operator.orders.reprint'],
]);

it('reprints a printed order at no charge, keeping the reason', function () {
    $order = confirmedOrder();
    printEverything($order);

    $this->actingAs($this->operator)
        ->get(route('operator.print-jobs.index'))
        ->assertSee('Reimprimir');

    $this->actingAs($this->operator)
        ->post(route('operator.orders.reprint', $order), ['reason' => 'smudged'])
        ->assertSessionHas('status', "Folio #{$order->folio} enviado otra vez a imprimir (2 trabajos), sin cobrar.");

    $reprints = PrintJob::whereNotNull('reprint_of_id')->get();
    expect($reprints)->toHaveCount(2)
        ->and($reprints->pluck('status')->unique()->all())->toBe([PrintJobStatus::Queued])
        ->and($reprints->pluck('price')->unique()->all())->toBe(['0.00'])
        ->and($reprints->pluck('reprint_reason')->unique()->all())->toBe([ReprintReason::Smudged])
        ->and($reprints->pluck('reprinted_by')->unique()->all())->toBe([$this->operator->id])
        ->and($reprints->pluck('page_range')->all())->toBe(['1', '2'])
        ->and($order->fresh('printJobs')->counterStatus())->toBe(PrintJobStatus::Printed);
});

it('only reprints orders already printed', function () {
    $order = confirmedOrder();

    $this->actingAs($this->operator)
        ->post(route('operator.orders.reprint', $order), ['reason' => 'jam'])
        ->assertSessionHasErrors('order', errorBag: 'queue');

    expect(PrintJob::whereNotNull('reprint_of_id')->count())->toBe(0);
});

it('asks why it is reprinted', function () {
    $order = confirmedOrder();
    printEverything($order);

    $this->actingAs($this->operator)
        ->post(route('operator.orders.reprint', $order), ['reason' => 'porque sí'])
        ->assertSessionHasErrors(['reason' => 'Elige por qué se reimprime.'], errorBag: 'queue');
});

it('reprints only the pages the counter chose, once each', function () {
    $order = confirmedOrder();
    $order->update(['copies' => 3]);
    $order->printJobs()->update(['copies' => 3]);
    printEverything($order);

    $this->actingAs($this->operator)
        ->get(route('operator.print-jobs.index'))
        ->assertSee(e(json_encode([['name' => 'Tarea de inglés.pdf', 'pages' => '1-2']])), false);

    $this->actingAs($this->operator)
        ->post(route('operator.orders.reprint', $order), ['reason' => 'jam', 'what' => 'pages', 'pages' => [0 => '2']])
        ->assertSessionHas('status', "Folio #{$order->folio} enviado otra vez a imprimir, solo las páginas elegidas (1 trabajo), sin cobrar.");

    $reprint = PrintJob::whereNotNull('reprint_of_id')->sole();
    expect($reprint)
        ->page_range->toBe('2')
        ->copies->toBe(1)
        ->color->toBeFalse();
});

it('says so when the chosen pages are not in the order', function () {
    $order = confirmedOrder();
    printEverything($order);

    $this->actingAs($this->operator)
        ->post(route('operator.orders.reprint', $order), ['reason' => 'jam', 'what' => 'pages', 'pages' => [0 => '7-9']])
        ->assertSessionHasErrors(['order' => "Esas páginas no están en el folio #{$order->folio}. Revisa los números."], errorBag: 'queue');

    $this->actingAs($this->operator)
        ->post(route('operator.orders.reprint', $order), ['reason' => 'jam', 'what' => 'pages', 'pages' => [0 => '']])
        ->assertSessionHasErrors(['pages' => 'Escribe qué páginas se reimprimen.'], errorBag: 'queue');

    $this->actingAs($this->operator)
        ->post(route('operator.orders.reprint', $order), ['reason' => 'jam', 'what' => 'pages', 'pages' => [0 => 'la tres']])
        ->assertSessionHasErrors(['pages.0' => 'Escribe las páginas así: 3 o 3-4, 7'], errorBag: 'queue');

    expect(PrintJob::whereNotNull('reprint_of_id')->count())->toBe(0);
});

it('keeps files in a folder per month, in Mexico time', function () {
    $order = Order::factory()->create();
    $order->forceFill(['created_at' => '2026-12-01 03:00:00'])->save();

    expect($order->storageDir())->toBe("orders/2026-11/{$order->id}");
});

it('downloads a Word file together with the PDF it prints from', function () {
    $order = confirmedOrder();
    $disk = Storage::disk(config('printing.disk'));
    $order->files()->delete();
    $disk->put($order->storageDir().'/d1.docx', 'PK-word');
    $disk->put($order->storageDir().'/d1.pdf', '%PDF-word');
    $order->files()->create([
        'kind' => OrderFileKind::Document, 'original_name' => 'Oficio.docx', 'size_bytes' => 7, 'pages' => 1,
        'mime' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
        'path' => $order->storageDir().'/d1.docx', 'pdf_path' => $order->storageDir().'/d1.pdf',
    ]);

    $response = $this->actingAs($this->operator)->get(route('operator.orders.download', $order));
    $response->assertOk()->assertDownload("pedido-{$order->folio}.zip");

    $zip = new ZipArchive;
    $zip->open($response->baseResponse->getFile()->getPathname());
    expect([$zip->getNameIndex(0), $zip->getNameIndex(1)])->toBe(['1-Oficio.docx', '1-Oficio.pdf'])
        ->and($zip->getFromName('1-Oficio.pdf'))->toBe('%PDF-word');
});
