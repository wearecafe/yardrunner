<?php

namespace Tests\Feature\YardRunner;

use App\Models\CreditNote;
use App\Models\Customer;
use App\Models\CycleCount;
use App\Models\Invoice;
use App\Models\Order;
use App\Models\Organization;
use App\Models\PriceList;
use App\Models\Product;
use App\Models\PurchaseOrder;
use App\Models\Rental;
use App\Models\RentalUnit;
use App\Models\Shipment;
use App\Models\Tenant;
use App\Models\User;
use App\Tenancy\CurrentTenant;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\View\View;
use Tests\TestCase;

/**
 * People without See costs and margins never receive a cost, on any page of
 * the demo yard, even in data the page doesn't show.
 */
class CostVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_costs_never_reach_someone_who_may_not_see_them(): void
    {
        $this->artisan('yardrunner:demo:reset')->assertSuccessful();
        $tenant = Tenant::query()->where('slug', 'escarpment-stone')->firstOrFail();
        CurrentTenant::set($tenant);

        $records = [
            'order' => Order::query()->where('status', 'fulfilled')->first(),
            'product' => Product::query()->where('kind', 'sale')->whereNotNull('cost_cents')->first(),
            'shipment' => Shipment::query()->first(),
            'creditNote' => CreditNote::query()->first(),
            'rental' => Rental::query()->first(),
            'organization' => Organization::query()->first(),
            'priceList' => PriceList::query()->first(),
            'customer' => Customer::query()->first(),
            'invoice' => Invoice::query()->first(),
            'unit' => RentalUnit::query()->first(),
            'purchaseOrder' => PurchaseOrder::query()->first(),
            'cycleCount' => CycleCount::query()->first(),
        ];

        $sales = $this->leaks('Ryan Tran', $tenant, $records);
        $this->assertGreaterThan(20, $sales['pages']);
        $this->assertSame([], $sales['costs']);

        // The sweep does see costs when they're there.
        $this->assertArrayHasKey('products.index', $this->leaks('Gord Hessels', $tenant, $records)['costs']);
    }

    /**
     * @param  array<string, mixed>  $records
     * @return array{pages: int, costs: array<string, list<string>>}
     */
    private function leaks(string $name, Tenant $tenant, array $records): array
    {
        $this->actingAs(User::query()->where('tenant_id', $tenant->id)->where('name', $name)->firstOrFail());
        $pages = 0;
        $costs = [];

        foreach (Route::getRoutes() as $route) {
            $routeName = $route->getName();

            if ($routeName === null || ! in_array('GET', $route->methods(), true) || preg_match('/^(admin|portal|_|dev\/)/', $route->uri()) === 1) {
                continue;
            }

            $parameters = array_intersect_key($records, array_flip($route->parameterNames()));

            if (count(array_filter($parameters)) !== count($route->parameterNames())) {
                continue;
            }

            $response = $this->get(route($routeName, $parameters));

            if ($response->getStatusCode() !== 200 || ! property_exists($response->baseResponse, 'original') || ! $response->baseResponse->original instanceof View) {
                continue;
            }

            $pages++;
            $props = (string) json_encode($response->baseResponse->original->getData()['page']['props'] ?? []);

            if (preg_match_all('/"([a-z_]*cost[a-z_]*)":"?-?\d+/', $props, $found) > 0) {
                $costs[$routeName] = array_values(array_unique($found[1]));
            }
        }

        return ['pages' => $pages, 'costs' => $costs];
    }
}
