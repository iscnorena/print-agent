<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\BetaTester;
use App\Models\Business;
use App\Models\Customer;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Superadmin: the phones that get a shop's extras while they are being tested.
 */
class BetaTesterController extends Controller
{
    public function store(Request $request, Business $business): RedirectResponse
    {
        $typed = trim((string) $request->input('tester_phone'));
        $request->merge([
            'tester_name' => Str::squish((string) $request->input('tester_name')),
            'tester_phone' => Customer::normalizePhone($typed) ?? $typed,
        ]);
        $data = $request->validateWithBag('tester', [
            'tester_name' => ['required', 'string', 'max:60'],
            'tester_phone' => ['required', 'regex:/^\d{10}$/', Rule::unique('beta_testers', 'phone')->where('business_id', $business->id)],
        ], [
            'tester_name.required' => 'Escribe su nombre.',
            'tester_name.max' => 'El nombre puede tener máximo 60 caracteres.',
            'tester_phone.required' => 'Escribe su WhatsApp a 10 dígitos.',
            'tester_phone.regex' => 'Escribe su WhatsApp a 10 dígitos, por ejemplo 741 137 0495.',
            'tester_phone.unique' => 'Ese número ya está en la lista.',
        ]);

        $tester = $business->betaTesters()->create(['name' => $data['tester_name'], 'phone' => $data['tester_phone']]);

        return self::back($business, "{$tester->name} ya es betatester.");
    }

    public function destroy(Business $business, BetaTester $tester): RedirectResponse
    {
        abort_unless($tester->business_id === $business->id, 404);
        $tester->delete();

        return self::back($business, "{$tester->name} ya no es betatester.");
    }

    private static function back(Business $business, string $status): RedirectResponse
    {
        return redirect()->to(route('admin.businesses.edit', $business).'#testers')->with('status', $status);
    }
}
