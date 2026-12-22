<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveBusinessRequest;
use App\Models\Business;
use App\Models\Location;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;
use Illuminate\View\View;

/**
 * Superadmin: the print shops on the platform, their name, color and address.
 */
class BusinessController extends Controller
{
    public function index(): View
    {
        return view('admin.businesses.index', [
            'businesses' => Business::query()->with('host')->withCount(['locations', 'users'])->orderBy('name')->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.businesses.form', [
            'editing' => new Business(['primary_color' => '#C8157A', 'is_active' => true]),
            'hosts' => self::hosts(),
        ]);
    }

    public function store(SaveBusinessRequest $request): RedirectResponse
    {
        $business = Business::create($request->validated());
        self::ensureCounter($business);

        return redirect()->route('admin.businesses.index')->with('status', "Negocio \"{$business->name}\" creado.");
    }

    public function edit(Business $business): View
    {
        return view('admin.businesses.form', [
            'editing' => $business,
            'hosts' => self::hosts($business),
            'users' => $business->users()->orderBy('name')->get(),
            'testers' => $business->betaTesters()->orderBy('name')->get(),
        ]);
    }

    public function update(SaveBusinessRequest $request, Business $business): RedirectResponse
    {
        $business->update($request->validated());
        self::ensureCounter($business);

        return redirect()->route('admin.businesses.index')->with('status', "Cambios de \"{$business->name}\" guardados.");
    }

    /**
     * The QR of a shop another shop's bot serves, to print for its counter.
     */
    public function qr(Business $business): Response
    {
        $link = $business->pickupLink();
        abort_if($link === null, 404);
        $writer = new Writer(new ImageRenderer(new RendererStyle(600, 2), new SvgImageBackEnd));

        return response($writer->writeString($link), 200, [
            'Content-Type' => 'image/svg+xml',
            'Content-Disposition' => 'attachment; filename="qr-'.$business->subdomain.'.svg"',
        ]);
    }

    /**
     * Shops whose bot can serve others: their own WhatsApp number, not served themselves.
     *
     * @return Collection<int, Business>
     */
    private static function hosts(?Business $except = null): Collection
    {
        return Business::query()
            ->whereNull('host_business_id')
            ->whereNotNull('whatsapp_phone_number_id')
            ->when($except?->exists, fn ($query) => $query->whereKeyNot($except->id))
            ->orderBy('name')
            ->get();
    }

    /**
     * A shop served by another's bot needs a counter for its orders, printer or not.
     */
    private static function ensureCounter(Business $business): void
    {
        if (! $business->isHosted()) {
            return;
        }

        $location = $business->locations()->orderBy('id')->first();
        if ($location === null) {
            Location::create(['business_id' => $business->id, 'name' => $business->name, 'address' => $business->address, 'is_active' => true]);
        } elseif ($location->address !== $business->address) {
            $location->update(['address' => $business->address]);
        }
    }
}
