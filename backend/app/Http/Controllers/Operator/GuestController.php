<?php

namespace App\Http\Controllers\Operator;

use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\Guest;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * "Invitados": the counter registers who can use the bot and gives them their code.
 */
class GuestController extends Controller
{
    private const PER_PAGE = 50;

    public function index(Request $request, Business $business): View
    {
        $search = Str::squish((string) $request->query('q'));
        $digits = (string) preg_replace('/\D/', '', $search);

        return view('operator.guests.index', [
            'business' => $business,
            'search' => $search,
            'guests' => $business->guests()
                ->when($search !== '', fn ($query) => $query->where(fn ($query) => $query
                    ->where('name', 'like', '%'.addcslashes($search, '%_\\').'%')
                    ->when($digits !== '', fn ($query) => $query->orWhere('phone', 'like', '%'.substr($digits, -10).'%'))))
                ->latest('id')
                ->paginate(self::PER_PAGE)
                ->withQueryString(),
            'total' => $business->guests()->count(),
            'inside' => $business->guests()->whereNotNull('activated_at')->count(),
            'new' => $business->guests()->whereNull('activated_at')->find($request->session()->get('guest')),
        ]);
    }

    public function store(Request $request, Business $business): RedirectResponse
    {
        $country = (string) $request->input('country', '52');
        $typed = trim((string) $request->input('phone'));
        // "+52 744…" or "1 210…" typed with its prefix is the same number.
        $split = Guest::split(strlen((string) preg_replace('/\D/', '', $typed)) === 10 ? $country.preg_replace('/\D/', '', $typed) : $typed);
        $request->merge([
            'country' => $country,
            'name' => Str::squish((string) $request->input('name')),
            'phone' => $split !== null && $split[0] === $country ? $split[1] : $typed,
        ]);
        $data = $request->validate([
            'name' => ['required', 'string', 'max:60'],
            'country' => ['required', Rule::in(array_map(strval(...), array_keys(Guest::COUNTRIES)))],
            'phone' => ['required', 'digits:10', Rule::unique('guests', 'phone')->where('business_id', $business->id)->where('country', $country)],
        ], [
            'name.required' => 'Escribe su nombre.',
            'name.max' => 'El nombre puede tener máximo 60 caracteres.',
            'country.*' => 'Elige el país de su número.',
            'phone.required' => 'Escribe su celular.',
            'phone.digits' => 'Escribe su celular a 10 dígitos, sin la lada del país.',
            'phone.unique' => 'Ese celular ya está en la lista. Búscalo abajo.',
        ]);

        $guest = $business->guests()->create([...$data, ...Guest::newCode($business)]);

        return redirect()->route('operator.print-jobs.guests')->with('guest', $guest->id);
    }

    /**
     * Another code for who lost theirs or let it expire.
     */
    public function renew(Business $business, Guest $guest): RedirectResponse
    {
        abort_unless($guest->business_id === $business->id, 404);
        abort_if($guest->activated_at !== null, 409);
        $guest->update(Guest::newCode($business));

        return redirect()->route('operator.print-jobs.guests')->with('guest', $guest->id);
    }

    public function destroy(Business $business, Guest $guest): RedirectResponse
    {
        abort_unless($guest->business_id === $business->id, 404);
        $guest->delete();

        return redirect()->route('operator.print-jobs.guests')->with('status', "{$guest->name} ya no es invitado del bot.");
    }

    /**
     * The guest's card, to print and cut.
     */
    public function card(Business $business, Guest $guest): View
    {
        abort_unless($guest->business_id === $business->id && $guest->activated_at === null, 404);
        $link = $business->botChatLink();

        return view('operator.guests.card', [
            'business' => $business,
            'guest' => $guest,
            'number' => $business->botNumber(),
            'qr' => $link === null ? null : 'data:image/svg+xml;base64,'.base64_encode(
                (new Writer(new ImageRenderer(new RendererStyle(300, 0), new SvgImageBackEnd)))->writeString($link.'?text='.rawurlencode('Hola'))
            ),
        ]);
    }
}
