<?php

use App\Enums\Channel;
use App\Enums\PrintJobStatus;
use App\Enums\ReprintReason;
use App\Models\Business;
use App\Models\Location;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\PrintJobService;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake(config('printing.disk'));
    $this->business = onBusiness(Business::factory()->create(['price_bw' => 1, 'price_color_half' => 5, 'price_color_full' => 7]));
    $this->location = Location::factory()->create(['business_id' => $this->business->id]);
    $this->printer = Printer::factory()->create(['location_id' => $this->location->id, 'name' => 'Brother casa']);
    $this->operator = User::factory()->create(['business_id' => $this->business->id, 'name' => 'Lupita']);
});

/**
 * A printed counter job: 4 pages (color, color, black, black), 2 copies.
 */
function printedForWaste(Printer $printer): PrintJob
{
    $job = PrintJob::factory()->queuedOn($printer)->create([
        'channel' => Channel::Web, 'original_name' => 'tarea.pdf', 'copies' => 2, 'color' => true,
        'total_pages' => 4, 'page_color_areas' => [0.9, 0.3, 0.0, 0.0],
        'status' => PrintJobStatus::Printed, 'printed_at' => now(),
    ]);
    Storage::disk(config('printing.disk'))->put($job->pdf_path, '%PDF');

    return $job;
}

it('counts the sheets reprinted, what they are worth and why', function () {
    $service = app(PrintJobService::class);
    $job = printedForWaste($this->printer);
    $service->reprint($job, ReprintReason::Jam, $this->operator);                  // 4 pages × 2 copies: 8 sheets, $28
    $service->reprint($job, ReprintReason::Smudged, $this->operator, [1]);         // page 1 once: 1 sheet, $7

    $this->actingAs($this->operator)
        ->get(route('operator.print-jobs.waste'))
        ->assertOk()
        ->assertSeeInOrder(['9', 'hojas reimpresas', '$35', 'a precio de venta', '2', 'reimpresiones'])
        ->assertSeeInOrder(['Por motivo', 'Atasco de papel', '8 hojas', '1 vez', '$28', 'Hoja manchada', '1 hoja'])
        ->assertSeeInOrder(['Por impresora', 'Brother casa', '9 hojas'])
        ->assertSeeInOrder(['Por quién reimprimió', 'Lupita', '9 hojas'])
        ->assertSee('tarea.pdf');
});

it('only counts this business and the chosen period', function () {
    $service = app(PrintJobService::class);
    $old = $service->reprint(printedForWaste($this->printer), ReprintReason::Jam, $this->operator);
    $old->forceFill(['created_at' => now()->subMonthsNoOverflow(2)])->save();

    $other = Business::factory()->create();
    $otherPrinter = Printer::factory()->create(['location_id' => Location::factory()->create(['business_id' => $other->id])->id]);
    $service->reprint(printedForWaste($otherPrinter), ReprintReason::Jam, null);

    $this->actingAs($this->operator)
        ->get(route('operator.print-jobs.waste'))
        ->assertOk()
        ->assertSee('Sin reimpresiones en este periodo');

    $from = now(config('printing.display_timezone'))->subMonthsNoOverflow(3)->format('Y-m-d');
    $this->actingAs($this->operator)
        ->get(route('operator.print-jobs.waste', ['periodo' => 'rango', 'desde' => $from, 'hasta' => now()->format('Y-m-d')]))
        ->assertSeeInOrder(['8', 'hojas reimpresas']);
});

it('is only for the staff of this business', function () {
    $this->get(route('operator.print-jobs.waste'))->assertRedirect();

    $this->actingAs(User::factory()->create(['business_id' => Business::factory()->create()->id]))
        ->get(route('operator.print-jobs.waste'))
        ->assertRedirect()->assertSessionHasErrors();
});
