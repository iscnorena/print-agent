<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Requests\Admin\SaveBusinessRequest;
use App\Models\Business;
use Illuminate\Http\RedirectResponse;
use Illuminate\View\View;

/**
 * Superadmin: the print shops on the platform, their name, color and address.
 */
class BusinessController extends Controller
{
    public function index(): View
    {
        return view('admin.businesses.index', [
            'businesses' => Business::query()->withCount(['locations', 'users'])->orderBy('name')->get(),
        ]);
    }

    public function create(): View
    {
        return view('admin.businesses.form', [
            'editing' => new Business(['primary_color' => '#C8157A', 'is_active' => true]),
        ]);
    }

    public function store(SaveBusinessRequest $request): RedirectResponse
    {
        $business = Business::create($request->validated());

        return redirect()->route('admin.businesses.index')->with('status', "Negocio \"{$business->name}\" creado.");
    }

    public function edit(Business $business): View
    {
        return view('admin.businesses.form', ['editing' => $business]);
    }

    public function update(SaveBusinessRequest $request, Business $business): RedirectResponse
    {
        $business->update($request->validated());

        return redirect()->route('admin.businesses.index')->with('status', "Cambios de \"{$business->name}\" guardados.");
    }
}
