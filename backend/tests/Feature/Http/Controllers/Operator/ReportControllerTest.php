<?php

use App\Enums\CustomerStanding;
use App\Enums\OrderStatus;
use App\Enums\PrintJobStatus;
use App\Models\Business;
use App\Models\Customer;
use App\Models\CustomerSearch;
use App\Models\Location;
use App\Models\Order;
use App\Models\Printer;
use App\Models\PrintJob;
use App\Models\User;
use App\Services\Customers\CustomerStandings;

beforeEach(function () {
    $this->business = onBusiness(Business::factory()->create(['price_bw' => 1, 'price_color_half' => 5, 'price_color_full' => 7]));
    $this->location = Location::factory()->create(['business_id' => $this->business->id]);
    $this->printer = Printer::factory()->create(['location_id' => $this->location->id]);
    $this->operator = User::factory()->create(['business_id' => $this->business->id]);
});

/**
 * A customer's WhatsApp order with one job: picked up (charged and printed), still waiting, or expired.
 *
 * @param  list<float>  $areas  color share of each page
 */
function customerOrder(Customer $customer, Location $location, string $state, array $areas = [0.0], bool $color = false, int $copies = 1, ?float $total = null): Order
{
    $order = Order::factory()->create([
        'location_id' => $location->id, 'customer_id' => $customer->id, 'status' => OrderStatus::Confirmed,
        'confirmed_at' => now(), 'total' => $total, 'paid_at' => $state === 'picked' ? now() : null,
    ]);
    $order->forceFill(['folio' => "{$order->id}-".substr((string) $customer->phone, -4)])->save();
    PrintJob::factory()->create([
        'location_id' => $location->id, 'customer_id' => $customer->id, 'order_id' => $order->id,
        'total_pages' => count($areas), 'page_color_areas' => $areas, 'color' => $color, 'copies' => $copies,
        ...match ($state) {
            'picked' => ['status' => PrintJobStatus::Printed, 'paid_at' => now(), 'queued_at' => now(), 'printed_at' => now()],
            'waiting' => ['status' => PrintJobStatus::Ready, 'ready_at' => now()],
            'expired' => ['status' => PrintJobStatus::Expired, 'ready_at' => now()->subDays(8)],
        },
    ]);

    return $order;
}

function shopCustomer(Business $business, string $name): Customer
{
    return Customer::factory()->create(['business_id' => $business->id, 'profile_name' => $name]);
}

describe('customer standing', function () {
    it('tells new, reliable, sometimes and never apart', function () {
        $new = shopCustomer($this->business, 'Nueva');
        customerOrder($new, $this->location, 'waiting');
        $reliable = shopCustomer($this->business, 'Siempre');
        customerOrder($reliable, $this->location, 'picked');
        customerOrder($reliable, $this->location, 'picked');
        $sometimes = shopCustomer($this->business, 'Aveces');
        customerOrder($sometimes, $this->location, 'picked');
        customerOrder($sometimes, $this->location, 'expired');
        $once = shopCustomer($this->business, 'Una vez');
        customerOrder($once, $this->location, 'expired');
        $never = shopCustomer($this->business, 'Nunca');
        customerOrder($never, $this->location, 'expired');
        customerOrder($never, $this->location, 'expired');

        $standings = app(CustomerStandings::class)->for([$new->id, $reliable->id, $sometimes->id, $once->id, $never->id]);

        expect($standings[$new->id]['standing'])->toBe(CustomerStanding::New)
            ->and($standings[$reliable->id])->toMatchArray(['standing' => CustomerStanding::Reliable, 'pickedUp' => 2, 'leftBehind' => 0])
            ->and($standings[$sometimes->id])->toMatchArray(['standing' => CustomerStanding::Sometimes, 'pickedUp' => 1, 'leftBehind' => 1])
            ->and($standings[$once->id]['standing'])->toBe(CustomerStanding::Sometimes)
            ->and($standings[$never->id])->toMatchArray(['standing' => CustomerStanding::Never, 'pickedUp' => 0, 'leftBehind' => 2]);
    });

    it('counts an order once however many files it has', function () {
        $customer = shopCustomer($this->business, 'Ana');
        $order = customerOrder($customer, $this->location, 'picked');
        PrintJob::factory()->create(['location_id' => $this->location->id, 'customer_id' => $customer->id, 'order_id' => $order->id, 'status' => PrintJobStatus::Printed, 'queued_at' => now()]);

        expect(app(CustomerStandings::class)->for([$customer->id])[$customer->id]['pickedUp'])->toBe(1);
    });

    it('shows the color on the counter cards with its legend', function () {
        $customer = shopCustomer($this->business, 'Pepe');
        customerOrder($customer, $this->location, 'expired');
        customerOrder($customer, $this->location, 'expired');
        customerOrder($customer, $this->location, 'waiting');

        $this->actingAs($this->operator)
            ->get(route('operator.print-jobs.index'))
            ->assertOk()
            ->assertSeeInOrder(['Nuevo', 'primer pedido', 'Sí pasa', 'recoge todos sus pedidos', 'A veces', 'No pasa'])
            ->assertSeeInOrder(['Pepe', 'pill-off', 'Ha recogido 0 · dejó 2 sin recoger', 'No pasa']);
    });
});

describe('reports page', function () {
    it('adds up sheets, money, black and white against color and the top customers', function () {
        $ana = shopCustomer($this->business, 'Ana');
        customerOrder($ana, $this->location, 'picked', [0.0, 0.0, 0.0], copies: 2, total: 6);       // 6 B/N pages, $6
        $luis = shopCustomer($this->business, 'Luis');
        customerOrder($luis, $this->location, 'picked', [0.9, 0.0], color: true, total: 8);         // all in color: 1 full $7 + 1 without color $1
        customerOrder($luis, $this->location, 'expired', [0.0], total: 1);

        $this->actingAs($this->operator)
            ->get(route('operator.print-jobs.reports'))
            ->assertOk()
            ->assertSeeInOrder(['8', 'hojas impresas', '$14', 'cobrado', '2', 'pedidos'])
            ->assertSeeInOrder(['75% B/N', '6 páginas', '$6', '25% color', '2 páginas', '$8'])
            ->assertSeeInOrder(['Quién imprime más', 'Ana', 'Sí pasa', '6', '$6', 'Luis', 'A veces', '2', '$8'])
            ->assertSeeInOrder(['Pedidos sin recoger', '1 pedido venció', '$1', 'Luis']);
    });

    it('lists what customers search, grouping the same words', function () {
        $customer = shopCustomer($this->business, 'Ana');
        CustomerSearch::record($this->business, $customer, CustomerSearch::IMAGE, 'Aparato digestivo');
        CustomerSearch::record($this->business, $customer, CustomerSearch::IMAGE, 'aparato digestivo');
        CustomerSearch::record($this->business, $customer, CustomerSearch::IMAGE, 'volcanes');
        CustomerSearch::record($this->business, $customer, CustomerSearch::TOPIC, 'Benito Juárez');
        CustomerSearch::record(Business::factory()->create(), null, CustomerSearch::IMAGE, 'de otra papelería');

        $this->actingAs($this->operator)
            ->get(route('operator.print-jobs.reports'))
            ->assertOk()
            ->assertSeeInOrder(['Imágenes', 'Aparato digestivo', '2', 'volcanes', '1', 'Monografías', 'Benito Juárez', '1'])
            ->assertDontSee('de otra papelería');
    });

    it('only counts this business and the chosen period', function () {
        $old = customerOrder(shopCustomer($this->business, 'Vieja'), $this->location, 'picked', total: 1);
        $old->printJobs()->update(['queued_at' => now()->subWeeks(3)]);
        $other = Business::factory()->create();
        customerOrder(shopCustomer($other, 'Ajena'), Location::factory()->create(['business_id' => $other->id]), 'picked', total: 1);

        $this->actingAs($this->operator)
            ->get(route('operator.print-jobs.reports'))
            ->assertOk()
            ->assertSee('Todavía no se imprime nada en este periodo')
            ->assertDontSee('Vieja')
            ->assertDontSee('Ajena');

        $this->actingAs($this->operator)
            ->get(route('operator.print-jobs.reports', ['period' => 'month']))
            ->assertOk();
    });

    it('is only for the staff of this business', function () {
        $this->get(route('operator.print-jobs.reports'))->assertRedirect();

        $this->actingAs(User::factory()->create(['business_id' => Business::factory()->create()->id]))
            ->get(route('operator.print-jobs.reports'))
            ->assertRedirect()->assertSessionHasErrors();
    });
});
