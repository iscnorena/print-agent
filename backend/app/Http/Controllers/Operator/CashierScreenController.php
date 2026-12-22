<?php

namespace App\Http\Controllers\Operator;

use App\Enums\CashierMenu;
use App\Enums\UserRole;
use App\Http\Controllers\Controller;
use App\Models\Business;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;

/**
 * The cashiers' screen, set up from the counter: which menus it has and who logs in to it.
 */
class CashierScreenController extends Controller
{
    public function menus(Request $request, Business $business): RedirectResponse
    {
        $asked = (array) $request->input('menus');
        // One the shop does not offer now has its switch locked: it stays as it was.
        $on = array_filter(CashierMenu::cases(), fn (CashierMenu $menu): bool => $menu->isOfferedBy($business)
            ? in_array($menu->value, $asked, true)
            : $business->hasCashierMenu($menu));
        if (array_filter($on, fn (CashierMenu $menu): bool => $menu->isOfferedBy($business)) === []) {
            return self::back()->withErrors(['menus' => 'Deja encendido al menos un menú.'], 'cashierMenus');
        }
        $on = array_values(array_map(fn (CashierMenu $menu): string => $menu->value, $on));
        $business->update(['cashier_menus' => $on]);

        return self::back()->with('cashier_status', 'Guardado. Las cajeras lo ven al abrir otra página.');
    }

    public function store(Request $request, Business $business): RedirectResponse
    {
        $request->merge(['account_email' => Str::lower(trim((string) $request->input('account_email')))]);
        $data = $request->validateWithBag('cashierAccount', [
            'account_name' => ['required', 'string', 'max:60'],
            'account_email' => ['required', 'email', 'max:255', 'unique:users,email'],
        ], [
            'account_name.required' => 'Escribe su nombre.',
            'account_email.required' => 'Escribe el correo con el que va a entrar.',
            'account_email.email' => 'Escribe un correo válido.',
            'account_email.unique' => 'Ese correo ya tiene una cuenta.',
        ]);

        $user = new User(['name' => $data['account_name'], 'email' => $data['account_email']]);
        $user->role = UserRole::Cashier;
        $user->business_id = $business->id;
        $user->setPin(User::FIRST_PIN, first: true);

        return self::back()->with('cashier_status', "Listo. {$user->name} entra con su correo y el PIN ".User::FIRST_PIN.'; ahí elige el suyo.');
    }

    /**
     * She forgot it or it got locked: back to the first one, and her open sessions end.
     */
    public function resetPin(Business $business, User $user): RedirectResponse
    {
        abort_unless($user->business_id === $business->id && $user->isCashier(), 404);
        $user->setPin(User::FIRST_PIN, first: true);

        return self::back()->with('cashier_status', "Listo. {$user->name} entra otra vez con el PIN ".User::FIRST_PIN.' y elige uno nuevo.');
    }

    public function destroy(Business $business, User $user): RedirectResponse
    {
        abort_unless($user->business_id === $business->id && $user->isCashier(), 404);
        $user->delete();

        return self::back()->with('cashier_status', "{$user->name} ya no puede entrar.");
    }

    private static function back(): RedirectResponse
    {
        return redirect()->to(route('operator.print-jobs.index').'#cashier-screen');
    }
}
