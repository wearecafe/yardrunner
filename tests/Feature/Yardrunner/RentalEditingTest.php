<?php

namespace Tests\Feature\YardRunner;

use App\Enums\RentalStatus;
use App\Enums\RentalUnitStatus;
use App\Models\AuditEvent;
use App\Models\Customer;
use App\Models\DeliveryZone;
use App\Models\Location;
use App\Models\Product;
use App\Models\Rental;
use App\Models\RentalAgreement;
use App\Models\RentalPayment;
use App\Models\RentalUnit;
use App\Models\Stop;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * Changing a rental after it's made: editing, dragging it on the calendar,
 * paying for it from a link, and what stops once it's cancelled.
 */
class RentalEditingTest extends TestCase
{
    use RefreshDatabase;

    private Location $yard;

    private Product $saw;

    private RentalUnit $one;

    private RentalUnit $two;

    protected function setUp(): void
    {
        parent::setUp();

        config(['yardrunner.tax.driver' => 'flat', 'yardrunner.tax.flat_rate' => 0.13, 'yardrunner.payments.driver' => 'fake']);
        Storage::fake(config('yardrunner.files_disk'));
        $this->travelTo(CarbonImmutable::parse('2026-11-02 09:00', 'America/Toronto'));

        $this->signInToNewTenant();
        $this->yard = Location::query()->firstOrFail();
        $this->yard->update(['address_line1' => '100 Dundas St E', 'city' => 'Waterdown', 'region' => 'ON', 'postal_code' => 'L9H 7L6']);
        $this->saw = Product::factory()->rental(deposit: 10_000)->create(['name' => 'Cut-off saw', 'price_cents' => 10_000]);
        $this->one = RentalUnit::factory()->create(['product_id' => $this->saw->id, 'serial' => 'SAW-1']);
        $this->two = RentalUnit::factory()->create(['product_id' => $this->saw->id, 'serial' => 'SAW-2']);
    }

    /**
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function details(RentalUnit $unit, array $attributes = []): array
    {
        return [
            'customer_id' => Customer::query()->value('id') ?? Customer::factory()->create()->id,
            'location_id' => $this->yard->id,
            'starts_at' => '2026-11-03T08:00',
            'ends_at' => '2026-11-04T08:00',
            'fulfillment' => 'pickup',
            'damage_waiver' => false,
            'bill_fuel_cleaning' => true,
            'payment_method' => 'counter',
            'items' => [['product_id' => $this->saw->id, 'rental_unit_id' => $unit->id]],
            ...$attributes,
        ];
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function rental(RentalUnit $unit, array $attributes = [], bool $reserve = true): Rental
    {
        $this->post(route('rentals.store'), $this->details($unit, $attributes))->assertSessionHasNoErrors();
        $rental = Rental::query()->latest('id')->firstOrFail();

        if ($reserve) {
            $this->post(route('rentals.reserve', $rental))->assertSessionHasNoErrors();
        }

        return $rental->refresh();
    }

    public function test_editing_a_rental_reprices_it(): void
    {
        $rental = $this->rental($this->one);
        $this->assertSame([10_000, 11_300], [$rental->rental_cents, $rental->total_cents]);

        $this->put(route('rentals.update', $rental), $this->details($this->one, ['ends_at' => '2026-11-06T08:00', 'damage_waiver' => true]))->assertSessionHasNoErrors();
        $rental->refresh();

        // Three days, a 12% waiver and 13% tax.
        $this->assertSame([30_000, 3_600, 37_968], [$rental->rental_cents, $rental->waiver_cents, $rental->total_cents]);
        $this->assertSame(RentalStatus::Reserved, $rental->status);
        $this->assertSame('2026-11-06 08:00', $rental->ends_at->setTimezone('America/Toronto')->format('Y-m-d H:i'));
    }

    public function test_a_reservation_cant_be_edited_onto_a_booked_unit(): void
    {
        $this->rental($this->one);
        $other = $this->rental($this->two);

        $this->put(route('rentals.update', $other), $this->details($this->one))->assertSessionHasErrors('items');
        $this->assertSame($this->two->id, $other->items()->value('rental_unit_id'));
    }

    public function test_a_reservation_cant_be_dragged_onto_a_booked_unit_or_dates(): void
    {
        $this->rental($this->one);
        $other = $this->rental($this->two);
        $later = $this->rental($this->one, ['starts_at' => '2026-11-10T08:00', 'ends_at' => '2026-11-11T08:00']);

        $this->patch(route('rentals.move', $other), [
            'rental_item_id' => $other->items()->value('id'), 'rental_unit_id' => $this->one->id,
            'starts_at' => '2026-11-03T08:00', 'ends_at' => '2026-11-04T08:00',
        ])->assertSessionHasErrors('items');
        $this->assertSame($this->two->id, $other->items()->value('rental_unit_id'));

        $this->patch(route('rentals.move', $later), [
            'rental_item_id' => $later->items()->value('id'), 'rental_unit_id' => $this->one->id,
            'starts_at' => '2026-11-03T12:00', 'ends_at' => '2026-11-05T08:00',
        ])->assertSessionHasErrors('items');
        $this->assertSame('2026-11-10', $later->refresh()->starts_at->toDateString());
    }

    public function test_dragging_a_delivery_moves_its_runs_and_keeps_the_zone_picked_by_hand(): void
    {
        DeliveryZone::query()->create(['name' => 'Waterdown', 'postal_prefixes' => ['L9H'], 'fee_cents' => 5_000, 'position' => 1]);
        $far = DeliveryZone::query()->create(['name' => 'Far end', 'postal_prefixes' => ['L0R'], 'fee_cents' => 9_000, 'position' => 2]);
        $rental = $this->rental($this->one, [
            'fulfillment' => 'delivery', 'delivery_zone_id' => $far->id,
            'delivery_address' => ['line1' => '1 Main St', 'city' => 'Waterdown', 'region' => 'ON', 'postal_code' => 'L9H 1A1'],
        ]);
        $this->assertSame(9_000, $rental->delivery_fee_cents);
        $this->assertSame(['2026-11-03', '2026-11-04'], Stop::query()->orderBy('date')->get()->map(fn (Stop $s) => $s->date?->toDateString())->all());

        $this->patch(route('rentals.move', $rental), [
            'rental_item_id' => $rental->items()->value('id'), 'rental_unit_id' => $this->two->id,
            'starts_at' => '2026-11-05T08:00', 'ends_at' => '2026-11-07T08:00',
        ])->assertSessionHasNoErrors();
        $rental->refresh();

        $this->assertSame([20_000, 9_000], [$rental->rental_cents, $rental->delivery_fee_cents]);
        $this->assertSame($this->two->id, $rental->items()->value('rental_unit_id'));
        $this->assertSame(['2026-11-05', '2026-11-07'], Stop::query()->orderBy('date')->get()->map(fn (Stop $s) => $s->date?->toDateString())->all());
    }

    public function test_a_rental_that_is_out_cant_be_moved(): void
    {
        $rental = $this->rental($this->one);
        $rental->forceFill(['status' => RentalStatus::Out])->save();

        $this->patch(route('rentals.move', $rental), [
            'rental_item_id' => $rental->items()->value('id'), 'rental_unit_id' => $this->two->id,
            'starts_at' => '2026-11-05T08:00', 'ends_at' => '2026-11-07T08:00',
        ])->assertSessionHasErrors();
        $this->assertSame($this->one->id, $rental->items()->value('rental_unit_id'));
    }

    public function test_a_customer_pays_from_the_signing_link(): void
    {
        $rental = $this->rental($this->one);
        auth()->logout();

        $link = $this->post(route('rentals.public-sign.pay', $rental->signing_token))->assertRedirect()->headers->get('Location');
        $this->assertSame('pending', RentalPayment::query()->firstOrFail()->status->value);
        $this->get((string) $link)->assertRedirect(route('rentals.public-sign', $rental->signing_token));

        $rental->refresh();
        $this->assertSame([11_300, 0], [$rental->amount_paid_cents, $rental->balanceCents()]);
        $this->assertSame('4242', $rental->customer?->card_last4);

        // Opening it again, or paying again, takes nothing more.
        $this->get((string) $link);
        $this->post(route('rentals.public-sign.pay', $rental->signing_token));
        $this->assertSame(11_300, $rental->refresh()->amount_paid_cents);
        $this->assertSame(1, RentalPayment::query()->count());
    }

    public function test_the_card_on_file_is_charged_for_the_balance_once(): void
    {
        $rental = $this->rental($this->one);
        $this->post(route('rentals.charge-card', $rental))->assertSessionHasErrors('payment');

        $rental->customer?->forceFill(['card_last4' => '4242', 'card_brand' => 'visa', 'stripe_payment_method_id' => 'pm_x'])->save();
        $this->post(route('rentals.charge-card', $rental))->assertSessionHasNoErrors();
        $this->assertSame(0, $rental->refresh()->balanceCents());
        $this->post(route('rentals.charge-card', $rental))->assertSessionHasErrors();
        $this->post(route('rentals.agreement.pay', $rental))->assertSessionHasNoErrors();
        $this->assertSame(11_300, $rental->refresh()->amount_paid_cents);
    }

    public function test_no_more_is_taken_than_is_owing(): void
    {
        $rental = $this->rental($this->one);
        $this->post(route('rentals.payments.store', $rental), ['tender' => 'cash', 'amount' => '113.01'])->assertSessionHasErrors('amount');
        $this->post(route('rentals.payments.store', $rental), ['tender' => 'cash', 'amount' => '113.00'])->assertSessionHasNoErrors();
        $this->post(route('rentals.payments.store', $rental), ['tender' => 'cash', 'amount' => '113.00'])->assertSessionHasErrors('amount');
        $this->assertSame(11_300, $rental->refresh()->amount_paid_cents);
    }

    public function test_a_cancelled_rental_takes_no_money_and_sends_no_link(): void
    {
        $rental = $this->rental($this->one);
        $rental->customer?->forceFill(['card_last4' => '4242', 'card_brand' => 'visa', 'stripe_payment_method_id' => 'pm_x'])->save();
        $this->post(route('rentals.cancel', $rental))->assertSessionHasNoErrors();

        $this->post(route('rentals.charge-card', $rental))->assertSessionHasErrors();
        $this->post(route('rentals.payment-link', $rental))->assertSessionHasErrors();
        $this->post(route('rentals.payments.store', $rental), ['tender' => 'cash', 'amount' => '50'])->assertSessionHasErrors();
        $this->post(route('rentals.signing-link', $rental))->assertSessionHasErrors();
        auth()->logout();
        $this->post(route('rentals.public-sign.pay', $rental->signing_token));

        $this->assertSame(0, RentalPayment::query()->count());
    }

    private function signed(): Rental
    {
        $rental = $this->rental($this->one);
        $this->sign($rental);

        return $rental->refresh();
    }

    private function sign(Rental $rental): void
    {
        $this->post(route('rentals.public-sign.store', $rental->signing_token), ['signer_name' => 'Pat Walker', 'signature' => 'data:image/png;base64,iVBORw0KGgo=', 'acknowledged_training' => true])->assertSessionHasNoErrors();
    }

    /**
     * @return list<string>
     */
    private function changed(Rental $rental): array
    {
        $changes = [];
        $this->get(route('rentals.show', $rental))->assertOk()->assertInertia(function ($page) use (&$changes) {
            $changes = array_column($page->toArray()['props']['rental']['agreement']['changes'], 'label');
        });

        return $changes;
    }

    public function test_staff_are_warned_when_a_signed_rental_changes_and_can_keep_the_signature(): void
    {
        $rental = $this->signed();
        $this->assertSame([], $this->changed($rental));
        $this->post(route('rentals.agreement.changed', $rental), ['choice' => 'keep'])->assertSessionHasErrors('agreement');

        $longer = $this->details($this->one, ['ends_at' => '2026-11-06T08:00']);
        $this->put(route('rentals.update', $rental), $longer)->assertSessionHasNoErrors();
        $this->assertSame(['Due back', 'Total'], $this->changed($rental));
        // A warning, not a block.
        $this->assertTrue($rental->refresh()->isSigned());

        $this->post(route('rentals.agreement.changed', $rental), ['choice' => 'keep'])->assertSessionHasNoErrors();
        $this->assertSame([], $this->changed($rental));
        $this->assertTrue($rental->refresh()->isSigned());
        $this->assertSame('signature kept', AuditEvent::query()->where('subject_id', $rental->id)->where('event', 'like', 'signature%')->value('event'));

        // Another change warns again, against what was kept.
        $this->put(route('rentals.update', $rental), [...$longer, 'damage_waiver' => true]);
        $this->assertSame(['Total', 'Damage waiver'], $this->changed($rental));
    }

    public function test_a_changed_rental_can_be_signed_again_and_the_first_signature_stays_on_file(): void
    {
        $rental = $this->signed();
        $this->put(route('rentals.update', $rental), $this->details($this->two));
        $this->assertSame(['Equipment'], $this->changed($rental));

        $this->post(route('rentals.agreement.changed', $rental), ['choice' => 'sign_again'])->assertRedirect(route('rentals.agreement', $rental));
        $this->assertFalse($rental->refresh()->isSigned());
        $this->sign($rental);

        $this->assertTrue($rental->refresh()->isSigned());
        $this->assertSame([], $this->changed($rental));
        $agreements = RentalAgreement::query()->oldest('id')->get();
        $this->assertStringContainsString('SAW-1', $agreements[0]->summary['equipment'][0]);
        $this->assertStringContainsString('SAW-2', $agreements[1]->summary['equipment'][0]);
        $this->assertNotNull($agreements[0]->pdf_path);
    }

    public function test_units_are_added_and_changed_and_repairs_finish_once(): void
    {
        $unit = ['product_id' => $this->saw->id, 'location_id' => $this->yard->id, 'serial' => 'saw-3', 'status' => 'available', 'hour_meter' => 10, 'purchase_cost' => '1,250.50', 'service_interval_hours' => 50];
        $this->post(route('fleet.units.store'), [...$unit, 'purchase_cost' => '1250.50'])->assertSessionHasNoErrors();
        $three = RentalUnit::query()->where('serial', 'SAW-3')->firstOrFail();
        $this->assertSame(125_050, $three->purchase_cost_cents);
        $this->post(route('fleet.units.store'), [...$unit, 'purchase_cost' => null])->assertSessionHasErrors('serial');
        $this->put(route('fleet.units.update', $three), [...$unit, 'purchase_cost' => '1300', 'notes' => 'New blade'])->assertSessionHasNoErrors();
        $this->assertSame([130_000, 'New blade'], [$three->refresh()->purchase_cost_cents, $three->notes]);

        $this->post(route('maintenance.store'), ['rental_unit_id' => $three->id, 'kind' => 'repair', 'description' => 'Pull cord'])->assertSessionHasNoErrors();
        $this->assertSame(RentalUnitStatus::InShop, $three->refresh()->status);
        $record = $three->maintenance()->firstOrFail();
        $this->post(route('maintenance.complete', $record), ['cost' => '45.00', 'hour_meter' => 12])->assertSessionHasNoErrors();
        $this->assertSame([RentalUnitStatus::Available, '12.0', 4_500], [$three->refresh()->status, $three->hour_meter, $record->refresh()->cost_cents]);

        // A second tap doesn't overwrite what was recorded.
        $this->post(route('maintenance.complete', $record), ['cost' => '0'])->assertSessionHasErrors();
        $this->assertSame(4_500, $record->refresh()->cost_cents);
    }
}
