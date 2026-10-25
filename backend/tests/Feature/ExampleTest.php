<?php

namespace Tests\Feature;

// use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_platform_home_redirects_to_the_admin(): void
    {
        $response = $this->get('/');

        $response->assertRedirect('/admin');
    }
}
