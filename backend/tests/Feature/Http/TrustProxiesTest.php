<?php

use App\Models\Business;

it('builds https links when a local tunnel forwards an https request', function () {
    // The tunnel's domain is set as the business's custom domain (docs/desarrollo-local.md).
    Business::factory()->create(['custom_domain' => 'papeleria.ngrok-free.app']);

    $this->withServerVariables(['REMOTE_ADDR' => '127.0.0.1'])
        ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'papeleria.ngrok-free.app'])
        ->get('/login')
        ->assertSee('action="https://papeleria.ngrok-free.app/login"', false);
});

it('ignores forwarded headers from a remote address', function () {
    $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.9'])
        ->withHeaders(['X-Forwarded-Proto' => 'https', 'X-Forwarded-Host' => 'evil.example'])
        ->get('/login')
        ->assertSee('action="http://', false)
        ->assertDontSee('evil.example');
});
