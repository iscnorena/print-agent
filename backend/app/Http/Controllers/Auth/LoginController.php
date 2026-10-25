<?php

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Models\Business;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

/**
 * One login form for every host: on a business's host it admits that business's
 * operators (and the superadmin); on the bare domain only the superadmin.
 */
class LoginController extends Controller
{
    public function create(): View
    {
        return view('auth.login');
    }

    public function store(Request $request): RedirectResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
        ]);

        if (! Auth::attempt($credentials, $request->boolean('remember'))) {
            throw ValidationException::withMessages(['email' => 'Correo o contraseña incorrectos.']);
        }

        $business = app()->bound(Business::class) ? app(Business::class) : null;
        $user = $request->user();
        $allowed = $business !== null ? $user->canOperate($business) : $user->isSuperadmin();

        if (! $allowed) {
            Auth::logout();

            throw ValidationException::withMessages(['email' => 'Esta cuenta no tiene acceso a este negocio.']);
        }

        $request->session()->regenerate();

        return redirect()->intended(
            $business !== null ? route('operator.print-jobs.index') : route('admin.businesses.index'),
        );
    }

    public function destroy(Request $request): RedirectResponse
    {
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login');
    }
}
