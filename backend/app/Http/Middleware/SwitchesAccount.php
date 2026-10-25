<?php

namespace App\Http\Middleware;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

trait SwitchesAccount
{
    /**
     * Log out the current account and send the browser to the login form with
     * a message; JSON callers (the counter's live refresh) get a plain 403.
     */
    protected function switchAccount(Request $request, string $message): Response
    {
        if ($request->expectsJson()) {
            abort(403);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect()->route('login')->withErrors(['email' => $message]);
    }
}
