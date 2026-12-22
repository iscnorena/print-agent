{{-- What the cashiers' accounts see, and who has one. --}}
<section id="cashier-screen" class="card stack" style="gap: 12px;" aria-labelledby="cashier-screen-title">
    <div class="stack" style="gap: 2px;">
        <h2 id="cashier-screen-title" style="font-size: 15px;">Pantalla de cajera</h2>
        <p class="hint">Quien entra con una cuenta de cajera solo ve los menús encendidos.</p>
    </div>
    @if (session('cashier_status'))
        <p class="alert alert-ok" role="status" style="font-size: 14px; padding: 10px 12px;">{{ session('cashier_status') }}</p>
    @endif

    <form method="POST" action="{{ route('operator.print-jobs.cashier-screen.menus') }}" class="switches">
        @csrf
        @method('PUT')
        @foreach (\App\Enums\CashierMenu::cases() as $menu)
            @php $offered = $menu->isOfferedBy($business); @endphp
            <label class="switch">
                <span><b>{{ $menu->label() }}</b><span class="hint">{{ $offered ? $menu->hint() : 'Tu papelería no lo tiene activo' }}</span></span>
                <input type="checkbox" role="switch" name="menus[]" value="{{ $menu->value }}" @checked($offered && $business->hasCashierMenu($menu)) @disabled(! $offered) onchange="this.form.requestSubmit()">
            </label>
        @endforeach
        @error('menus', 'cashierMenus') <div class="error" role="alert">{{ $message }}</div> @enderror
        <noscript><button type="submit" class="btn btn-outline">Guardar</button></noscript>
    </form>

    @if ($cashierAccounts->isNotEmpty())
        <ul class="cashier-accounts">
            @foreach ($cashierAccounts as $account)
                <li>
                    <span><b>{{ $account->name }}</b><span class="hint">{{ $account->email }}</span>
                        @if ($account->pinLocked())
                            <span class="hint account-warn">PIN bloqueado por muchos intentos</span>
                        @elseif ($account->must_change_pin)
                            <span class="hint account-warn">Falta que entre con {{ \App\Models\User::FIRST_PIN }}</span>
                        @endif
                    </span>
                    <span class="account-actions">
                    @if ($account->pinLocked() || ! $account->must_change_pin)
                        <form method="POST" action="{{ route('operator.print-jobs.cashier-screen.reset-pin', $account) }}" data-name="{{ $account->name }}" onsubmit="return confirm('¿Restablecer el PIN de ' + this.dataset.name + '? Entrará otra vez con {{ \App\Models\User::FIRST_PIN }} y elegirá uno nuevo.')">
                            @csrf
                            <button type="submit" class="link-btn" aria-label="Restablecer el PIN de {{ $account->name }}">Restablecer PIN</button>
                        </form>
                    @endif
                    <form method="POST" action="{{ route('operator.print-jobs.cashier-screen.destroy', $account) }}" data-name="{{ $account->name }}" onsubmit="return confirm('¿Quitar la cuenta de ' + this.dataset.name + '? Ya no podrá entrar.')">
                        @csrf
                        @method('DELETE')
                        <button type="submit" class="link-btn" aria-label="Quitar la cuenta de {{ $account->name }}">Quitar</button>
                    </form>
                    </span>
                </li>
            @endforeach
        </ul>
    @endif

    <details class="cashier-new" @if ($errors->cashierAccount->any()) open @endif>
        <summary>{{ $cashierAccounts->isEmpty() ? 'Crear la primera cuenta' : 'Crear otra cuenta' }}</summary>
        <form method="POST" action="{{ route('operator.print-jobs.cashier-screen.store') }}" class="stack" style="gap: 10px; margin-top: 8px;" data-once>
            @csrf
            <div class="field">
                <label for="account_name">Nombre</label>
                <input id="account_name" class="input" name="account_name" maxlength="60" value="{{ old('account_name') }}" required autocomplete="off">
                @error('account_name', 'cashierAccount') <div class="error">{{ $message }}</div> @enderror
            </div>
            <div class="field">
                <label for="account_email">Correo</label>
                <input id="account_email" class="input" type="email" name="account_email" maxlength="255" value="{{ old('account_email') }}" required autocomplete="off" autocapitalize="off" spellcheck="false">
                @error('account_email', 'cashierAccount') <div class="error">{{ $message }}</div> @enderror
            </div>
            <p class="hint">Entra en {{ preg_replace('#^https?://#', '', route('login')) }} con su correo y el PIN <b>{{ \App\Models\User::FIRST_PIN }}</b>. La primera vez elige el suyo, de 4 números.</p>
            <button type="submit" class="btn btn-dark">Crear cuenta</button>
        </form>
    </details>
</section>
