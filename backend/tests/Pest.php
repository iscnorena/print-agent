<?php

use App\Models\Business;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\URL;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(RefreshDatabase::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

/**
 * Send the following requests (and route() URLs) to a business's own host.
 */
function onBusiness(Business $business): Business
{
    URL::forceRootUrl($business->url());

    return $business;
}

/**
 * Send the following requests to the bare base domain (superadmin pages).
 */
function onPlatform(): void
{
    URL::forceRootUrl(config('app.url'));
}

/**
 * A webhook body as Meta sends it: messages to one of the business numbers.
 *
 * @param  list<array<string, mixed>>  $messages
 * @return array<string, mixed>
 */
function whatsAppWebhook(string $phoneNumberId, array $messages, string $from = '5217441234567', string $profileName = 'Ana'): array
{
    return [
        'object' => 'whatsapp_business_account',
        'entry' => [[
            'id' => 'WABA_ID',
            'changes' => [[
                'field' => 'messages',
                'value' => [
                    'messaging_product' => 'whatsapp',
                    'metadata' => ['display_phone_number' => '527440000000', 'phone_number_id' => $phoneNumberId],
                    'contacts' => [['profile' => ['name' => $profileName], 'wa_id' => $from]],
                    'messages' => array_map(fn (array $message): array => [
                        'from' => $from,
                        'id' => 'wamid.'.fake()->unique()->uuid(),
                        'timestamp' => (string) now()->timestamp,
                        ...$message,
                    ], $messages),
                ],
            ]],
        ]],
    ];
}
