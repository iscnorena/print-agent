<?php

use App\Enums\OrderFileKind;
use App\Enums\OrderStatus;
use App\Enums\PrintJobStatus;
use App\Models\Business;
use App\Models\Location;
use App\Models\Order;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Services\PrintJobService;
use Illuminate\Support\Facades\Storage;

beforeEach(function () {
    Storage::fake(config('printing.disk'));
    $this->disk = Storage::disk(config('printing.disk'));
    $this->business = Business::factory()->create(['file_retention_days' => 7]);
    $this->location = Location::factory()->create(['business_id' => $this->business->id]);
    $this->printer = Printer::factory()->create(['location_id' => $this->location->id]);
});

function orderConfirmedDaysAgo(int $days): Order
{
    $order = Order::factory()->create([
        'business_id' => test()->business->id, 'location_id' => test()->location->id,
        'status' => OrderStatus::Confirmed, 'copies' => 1, 'confirmed_at' => now()->subDays($days), 'folio' => fake()->unique()->numerify('##-####'),
    ]);
    test()->disk->put($order->storageDir().'/a.pdf', '%PDF-');
    $order->files()->create(['kind' => OrderFileKind::Pdf, 'original_name' => 'a.pdf', 'mime' => 'application/pdf', 'size_bytes' => 5, 'path' => $order->storageDir().'/a.pdf', 'pages' => 1, 'page_color_areas' => [0.0]]);
    app(PrintJobService::class)->submitForOrder($order->load(['location', 'customer']), $order->storageDir().'/a.pdf', 'a.pdf', 1, null, false, 1);

    return $order->fresh('printJobs');
}

it('deletes the files of orders older than the business keeps them, keeping the details', function () {
    $old = orderConfirmedDaysAgo(8);
    $recent = orderConfirmedDaysAgo(3);
    $oldJob = $old->printJobs->first();

    $this->artisan('files:purge')->expectsOutput('Deleted the files of 1 order(s) and 0 job(s).')->assertSuccessful();

    expect($old->fresh())->files_deleted_at->not->toBeNull()->status->toBe(OrderStatus::Confirmed)
        ->and($old->files()->count())->toBe(1)
        ->and($oldJob->fresh()->status)->toBe(PrintJobStatus::Expired)
        ->and($this->disk->allFiles($old->storageDir()))->toBe([])
        ->and($this->disk->exists($oldJob->pdf_path))->toBeFalse()
        ->and($recent->fresh()->files_deleted_at)->toBeNull();
    $this->disk->assertExists($recent->storageDir().'/a.pdf');
});

it('follows each business\'s own retention', function () {
    $this->business->update(['file_retention_days' => 30]);
    $order = orderConfirmedDaysAgo(8);

    $this->artisan('files:purge')->assertSuccessful();

    expect($order->fresh()->files_deleted_at)->toBeNull();
});

it('leaves a job that is printing right now for the next run', function () {
    $order = orderConfirmedDaysAgo(8);
    $job = $order->printJobs->first();
    app(PrintJobService::class)->queue($job);

    $this->artisan('files:purge')->assertSuccessful();

    expect($job->fresh()->status)->toBe(PrintJobStatus::Queued);
    $this->disk->assertExists($job->pdf_path);
});

it('deletes the files of old web and counter jobs that are done', function () {
    $this->disk->put('print-jobs/old.pdf', '%PDF-');
    $this->disk->put('print-jobs/new.pdf', '%PDF-');
    $old = PrintJob::factory()->status(PrintJobStatus::Printed)->create(['location_id' => $this->location->id, 'pdf_path' => 'print-jobs/old.pdf']);
    $old->forceFill(['updated_at' => now()->subDays(8)])->saveQuietly();
    $new = PrintJob::factory()->status(PrintJobStatus::Printed)->create(['location_id' => $this->location->id, 'pdf_path' => 'print-jobs/new.pdf']);

    $this->artisan('files:purge')->expectsOutput('Deleted the files of 0 order(s) and 1 job(s).')->assertSuccessful();

    expect($old->fresh()->pdf_path)->toBeNull()->and($new->fresh()->pdf_path)->toBe('print-jobs/new.pdf');
    $this->disk->assertMissing('print-jobs/old.pdf');
});
