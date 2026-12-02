<?php

namespace App\Http\Controllers\Customer;

use App\Enums\Channel;
use App\Enums\PaperSize;
use App\Enums\PrintJobStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Customer\StoreUploadRequest;
use App\Models\Business;
use App\Services\Documents\UploadPreparer;
use App\Services\Orders\OrderQuote;
use App\Services\PrintJobService;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Public page where customers send a document or photos from their phone (link or QR at the counter).
 */
class UploadController extends Controller
{
    public function create(Business $business): View
    {
        $location = $business->locationForCustomerUploads();

        return view('customer.uploads.create', [
            'location' => $location,
            'supportsColor' => $location?->supportsColor() ?? false,
            'supportsDuplex' => $location?->supportsDuplex() ?? false,
        ]);
    }

    public function store(StoreUploadRequest $request, Business $business, UploadPreparer $preparer, PrintJobService $service): RedirectResponse
    {
        $location = $business->locationForCustomerUploads();
        abort_if($location === null, 503);

        $upload = $request->preparedUpload($preparer);

        $customer = $business->customers()->firstOrCreate(['phone' => $request->phone()]);
        if ($request->filled('name')) {
            $customer->update(['profile_name' => $request->string('name')->trim()->toString()]);
        }

        $job = $service->submitForCustomer(
            $location,
            $customer,
            $upload,
            Channel::Web,
            $request->printOptionsFor($upload),
        );

        return redirect()->route('customer.uploads.create')->with('submitted', [
            'folio' => $job->folio,
            'queued' => $job->status === PrintJobStatus::Queued,
            'file' => $job->original_name,
            'pages' => $job->total_pages,
            'options' => $job->optionsSummary(),
            'total' => $job->price === null ? null : OrderQuote::money((float) $job->price),
            'blurry' => $upload->blurry,
            'converted' => $upload->original !== null && $upload->original['extension'] !== 'pdf',
            'oficio' => $upload->resizedFrom === PaperSize::Oficio,
            'phone' => $customer->formattedPhone(),
        ]);
    }
}
