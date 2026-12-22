<?php

namespace App\Http\Controllers\Operator;

use App\Http\Controllers\Controller;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use Illuminate\View\View;

/**
 * The first time a cashier logs in, with the PIN everybody knows, she chooses her own.
 */
class PinController extends Controller
{
    public function edit(): View
    {
        return view('operator.pin');
    }

    public function update(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'pin' => ['bail', 'required', 'digits:4', Rule::notIn([User::FIRST_PIN]), 'not_regex:/^(\d)\1{3}$/', 'confirmed'],
        ], [
            'pin.required' => 'Escribe tu PIN nuevo.',
            'pin.digits' => 'El PIN lleva exactamente 4 números.',
            'pin.not_in' => 'Elige uno distinto de '.User::FIRST_PIN.'.',
            'pin.not_regex' => 'No repitas el mismo número cuatro veces.',
            'pin.confirmed' => 'Los dos PIN no son iguales. Escríbelos otra vez.',
        ]);

        $user = $request->user();
        $user->setPin($data['pin'], first: false);
        $request->session()->regenerate();
        $request->session()->put(User::PIN_SESSION_KEY, $user->pinMark());

        return redirect()->route('operator.print-jobs.index')->with('status', 'Listo, ese es tu PIN desde ahora.');
    }
}
