<?php

namespace App\Http\Controllers\Admin;

use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Superadmin: the accounts that log in to a shop's counter.
 */
class BusinessUserController extends Controller
{
    public function store(Request $request, Business $business): RedirectResponse
    {
        $data = $request->validateWithBag('user', [
            'user_name' => ['required', 'string', 'max:60'],
            'user_email' => ['required', 'email', 'max:255', 'unique:users,email'],
            'user_password' => ['required', 'string', 'min:8', 'max:100'],
        ], [
            'user_name.required' => 'Escribe el nombre de quien atiende.',
            'user_email.required' => 'Escribe su correo; con él entra al mostrador.',
            'user_email.email' => 'Escribe un correo válido.',
            'user_email.unique' => 'Ese correo ya tiene una cuenta.',
            'user_password.required' => 'Escribe una contraseña de al menos 8 caracteres.',
            'user_password.min' => 'La contraseña debe tener al menos 8 caracteres.',
        ]);

        $user = new User(['name' => $data['user_name'], 'email' => strtolower($data['user_email']), 'password' => $data['user_password']]);
        $user->role = UserRole::Operator;
        $user->business_id = $business->id;
        $user->save();

        return redirect()->route('admin.businesses.edit', $business)->with('status', "Cuenta de {$user->name} creada. Entra en {$business->url('/print')}");
    }
}
