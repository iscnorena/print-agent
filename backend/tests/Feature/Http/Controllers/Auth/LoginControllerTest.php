<?php

use App\Models\Business;
use App\Models\User;

beforeEach(function () {
    $this->business = Business::factory()->create();
    $this->operator = User::factory()->create([
        'business_id' => $this->business->id,
        'email' => 'mostrador@papeleria.test',
        'password' => 'secreto123',
    ]);
});

describe('on a business host', function () {
    beforeEach(fn () => onBusiness($this->business));

    it('shows the business name', function () {
        $this->get(route('login'))->assertOk()->assertSee($this->business->name);
    });

    it('logs its operator in and goes to the counter', function () {
        $this->post(route('login'), ['email' => 'mostrador@papeleria.test', 'password' => 'secreto123'])
            ->assertRedirect(route('operator.print-jobs.index'));

        $this->assertAuthenticatedAs($this->operator);
    });

    it('rejects an operator of another business', function () {
        $other = User::factory()->create(['password' => 'secreto123']);

        $this->post(route('login'), ['email' => $other->email, 'password' => 'secreto123'])
            ->assertSessionHasErrors(['email' => 'Esta cuenta no tiene acceso a este negocio.']);

        $this->assertGuest();
    });

    it('lets the superadmin in', function () {
        $superadmin = User::factory()->superadmin()->create(['password' => 'secreto123']);

        $this->post(route('login'), ['email' => $superadmin->email, 'password' => 'secreto123'])
            ->assertRedirect(route('operator.print-jobs.index'));

        $this->assertAuthenticatedAs($superadmin);
    });

    it('rejects a wrong password', function () {
        $this->post(route('login'), ['email' => 'mostrador@papeleria.test', 'password' => 'otra-cosa'])
            ->assertSessionHasErrors(['email' => 'Correo o contraseña incorrectos.']);

        $this->assertGuest();
    });

    it('blocks login after five attempts in a minute', function () {
        foreach (range(1, 5) as $attempt) {
            $this->post(route('login'), ['email' => 'mostrador@papeleria.test', 'password' => 'otra-cosa']);
        }

        $this->post(route('login'), ['email' => 'mostrador@papeleria.test', 'password' => 'secreto123'])
            ->assertTooManyRequests();

        $this->assertGuest();
    });

    it('logs out', function () {
        $this->actingAs($this->operator)
            ->post(route('logout'))
            ->assertRedirect(route('login'));

        $this->assertGuest();
    });

    it('sends logged-in users away from the login page', function () {
        $this->actingAs($this->operator)->get(route('login'))->assertRedirect();
    });
});

describe('on the platform domain', function () {
    beforeEach(fn () => onPlatform());

    it('logs the superadmin in and goes to the businesses list', function () {
        $superadmin = User::factory()->superadmin()->create(['password' => 'secreto123']);

        $this->post(route('login'), ['email' => $superadmin->email, 'password' => 'secreto123'])
            ->assertRedirect(route('admin.businesses.index'));

        $this->assertAuthenticatedAs($superadmin);
    });

    it('rejects operators', function () {
        $this->post(route('login'), ['email' => 'mostrador@papeleria.test', 'password' => 'secreto123'])
            ->assertSessionHasErrors(['email' => 'Esta cuenta no tiene acceso a este negocio.']);

        $this->assertGuest();
    });
});
