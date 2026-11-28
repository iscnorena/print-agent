<?php

use App\Enums\UserRole;
use App\Models\Business;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

beforeEach(function () {
    $this->business = Business::factory()->create(['subdomain' => 'demo']);
});

it('creates an operator of the only business', function () {
    $this->artisan('user:create', ['name' => 'Mostrador', 'email' => 'Mostrador@Papeleria.test'])
        ->expectsQuestion('Password (min. 8 characters)', 'secreto123')
        ->expectsQuestion('Repeat the password', 'secreto123')
        ->assertSuccessful();

    $user = User::sole();
    expect($user)
        ->name->toBe('Mostrador')
        ->email->toBe('mostrador@papeleria.test')
        ->role->toBe(UserRole::Operator)
        ->business_id->toBe($this->business->id)
        ->and(Hash::check('secreto123', $user->password))->toBeTrue();
});

it('creates a superadmin who belongs to no business', function () {
    $this->artisan('user:create', ['name' => 'Dueño', 'email' => 'owner@papeleria.test', '--superadmin' => true])
        ->expectsQuestion('Password (min. 8 characters)', 'secreto123')
        ->expectsQuestion('Repeat the password', 'secreto123')
        ->assertSuccessful();

    expect(User::sole())
        ->role->toBe(UserRole::Superadmin)
        ->business_id->toBeNull();
});

it('fails fast when the business does not exist', function () {
    $this->artisan('user:create', ['name' => 'Mostrador', 'email' => 'mostrador@papeleria.test', '--business' => 'nope'])
        ->assertFailed();

    expect(User::count())->toBe(0);
});

it('changes the password of an existing user after confirmation', function () {
    User::factory()->create(['business_id' => $this->business->id, 'email' => 'mostrador@papeleria.test', 'password' => 'vieja1234']);

    $this->artisan('user:create', ['name' => 'Mostrador', 'email' => 'mostrador@papeleria.test'])
        ->expectsConfirmation('User mostrador@papeleria.test already exists. Change its password?', 'yes')
        ->expectsQuestion('Password (min. 8 characters)', 'nueva1234')
        ->expectsQuestion('Repeat the password', 'nueva1234')
        ->assertSuccessful();

    expect(User::count())->toBe(1)
        ->and(Hash::check('nueva1234', User::sole()->password))->toBeTrue();
});

it('keeps a superadmin a superadmin when only the password changes', function () {
    User::factory()->superadmin()->create(['email' => 'owner@papeleria.test']);

    $this->artisan('user:create', ['name' => 'Dueño', 'email' => 'owner@papeleria.test'])
        ->expectsConfirmation('User owner@papeleria.test already exists. Change its password?', 'yes')
        ->expectsQuestion('Password (min. 8 characters)', 'nueva1234')
        ->expectsQuestion('Repeat the password', 'nueva1234')
        ->assertSuccessful();

    expect(User::sole())
        ->role->toBe(UserRole::Superadmin)
        ->business_id->toBeNull()
        ->and(Hash::check('nueva1234', User::sole()->password))->toBeTrue();
});

it('resets a password without --business even when there are several businesses', function () {
    Business::factory()->create();
    User::factory()->create(['business_id' => $this->business->id, 'email' => 'mostrador@papeleria.test']);

    $this->artisan('user:create', ['name' => 'Mostrador', 'email' => 'mostrador@papeleria.test'])
        ->expectsConfirmation('User mostrador@papeleria.test already exists. Change its password?', 'yes')
        ->expectsQuestion('Password (min. 8 characters)', 'nueva1234')
        ->expectsQuestion('Repeat the password', 'nueva1234')
        ->assertSuccessful();

    expect(User::sole())
        ->role->toBe(UserRole::Operator)
        ->business_id->toBe($this->business->id);
});

it('changes an existing account\'s access only when asked explicitly', function () {
    User::factory()->create(['business_id' => $this->business->id, 'email' => 'mostrador@papeleria.test']);

    $this->artisan('user:create', ['name' => 'Mostrador', 'email' => 'mostrador@papeleria.test', '--superadmin' => true])
        ->expectsConfirmation('User mostrador@papeleria.test already exists. Change its password?', 'yes')
        ->expectsQuestion('Password (min. 8 characters)', 'nueva1234')
        ->expectsQuestion('Repeat the password', 'nueva1234')
        ->assertSuccessful();

    expect(User::sole())
        ->role->toBe(UserRole::Superadmin)
        ->business_id->toBeNull();
});

it('rejects a short password', function () {
    $this->artisan('user:create', ['name' => 'Mostrador', 'email' => 'mostrador@papeleria.test'])
        ->expectsQuestion('Password (min. 8 characters)', 'corta')
        ->assertFailed();

    expect(User::count())->toBe(0);
});

it('rejects passwords that do not match', function () {
    $this->artisan('user:create', ['name' => 'Mostrador', 'email' => 'mostrador@papeleria.test'])
        ->expectsQuestion('Password (min. 8 characters)', 'secreto123')
        ->expectsQuestion('Repeat the password', 'secreto124')
        ->assertFailed();

    expect(User::count())->toBe(0);
});

it('rejects an invalid email', function () {
    $this->artisan('user:create', ['name' => 'Mostrador', 'email' => 'mostrador'])->assertFailed();
});
