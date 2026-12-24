<?php

namespace App\Models;

use App\Audit\Audited;
use App\Support\Money;
use App\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Lines keep a snapshot of SKU, description, unit and price so history
 * survives product edits.
 *
 * @property int $id
 * @property int $tenant_id
 * @property int $order_id
 * @property int|null $product_id
 * @property string|null $sku
 * @property string $description
 * @property string $quantity
 * @property string $unit unit code (e.g. tonne) or a selling unit's name
 * @property int|null $product_unit_id
 * @property string $unit_factor base units per unit sold
 * @property string|null $base_quantity
 * @property string $shipped_quantity in the line's unit
 * @property string $returned_quantity in the line's unit
 * @property int $pallets pallets charged a deposit
 * @property int $fee_pallets pallets charged a usage fee
 * @property string|null $price_source
 * @property int|null $category_rule_id the price list category rule that priced the line
 * @property int $unit_price_cents
 * @property string|null $unit_cost_cents cost per base unit, fixed when the order is invoiced
 * @property string|null $cost_source average | product | missing | none
 * @property int|null $list_price_cents the unit's retail price when it was invoiced
 * @property int $periods
 * @property string|null $period_unit
 * @property bool $price_overridden
 * @property int $line_total_cents
 * @property int $tax_cents
 * @property int $deposit_cents
 * @property int $container_deposit_cents the part of the deposit on bulk bags and other containers
 * @property string $returned_containers containers credited so far, with their goods or empty
 * @property int $pallet_fee_cents non-refundable pallet usage fees on the line, before tax
 * @property int $pallet_fee_tax_cents tax on the pallet usage fees
 * @property int $position
 * @property-read Product|null $product
 * @property-read ProductUnit|null $productUnit
 * @property-read Order $order
 */
#[Fillable([
    'order_id', 'product_id', 'product_unit_id', 'sku', 'description', 'quantity', 'unit',
    'unit_factor', 'base_quantity', 'shipped_quantity', 'returned_quantity', 'returned_containers', 'pallets', 'fee_pallets', 'unit_price_cents', 'unit_cost_cents', 'cost_source', 'list_price_cents', 'periods', 'period_unit', 'price_overridden',
    'price_source', 'category_rule_id', 'line_total_cents', 'tax_cents', 'deposit_cents', 'container_deposit_cents', 'pallet_fee_cents', 'pallet_fee_tax_cents', 'position',
])]
class OrderLine extends Model
{
    use Audited, BelongsToTenant;

    /** Changes to these are written to the audit log. */
    public const AUDITED = ['quantity', 'unit_price_cents', 'price_overridden'];

    protected function casts(): array
    {
        return [
            'quantity' => 'decimal:3',
            'unit_factor' => 'decimal:6',
            'base_quantity' => 'decimal:3',
            'shipped_quantity' => 'decimal:3',
            'returned_quantity' => 'decimal:3',
            'returned_containers' => 'decimal:3',
            'pallets' => 'integer',
            'fee_pallets' => 'integer',
            'unit_price_cents' => 'integer',
            'unit_cost_cents' => 'decimal:4',
            'list_price_cents' => 'integer',
            'periods' => 'integer',
            'price_overridden' => 'boolean',
            'line_total_cents' => 'integer',
            'tax_cents' => 'integer',
            'deposit_cents' => 'integer',
            'container_deposit_cents' => 'integer',
            'pallet_fee_cents' => 'integer',
            'pallet_fee_tax_cents' => 'integer',
            'position' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Order, $this>
     */
    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    /**
     * @return BelongsTo<Product, $this>
     */
    public function product(): BelongsTo
    {
        return $this->belongsTo(Product::class);
    }

    /**
     * @return BelongsTo<ProductUnit, $this>
     */
    public function productUnit(): BelongsTo
    {
        return $this->belongsTo(ProductUnit::class);
    }

    /**
     * Still to ship, in the line's unit.
     */
    public function remainingQuantity(): float
    {
        return max(0.0, round((float) $this->quantity - (float) $this->shipped_quantity, 3));
    }

    /**
     * What the first part of the line was charged, before tax. The whole
     * line is exactly its total, so parts returned or cancelled one after
     * another never add up to more than was charged.
     */
    public function amountFor(float $quantity): int
    {
        return $this->isWhole($quantity) ? $this->line_total_cents : Money::extend(max(0, $quantity), $this->unit_price_cents);
    }

    /** The tax on the first part of the line. */
    public function taxFor(float $quantity): int
    {
        return $this->line_total_cents > 0
            ? (int) round($this->tax_cents * $this->amountFor($quantity) / $this->line_total_cents)
            : 0;
    }

    /** The container (bulk bag) deposit on the first part of the line. */
    public function containerDepositFor(float $quantity): int
    {
        return $this->isWhole($quantity)
            ? $this->container_deposit_cents
            : (int) round($this->container_deposit_cents * max(0, $quantity) / (float) $this->quantity);
    }

    /** The deposit charged on each pallet the line ships on. */
    public function palletDepositEach(): int
    {
        return $this->pallets > 0 ? intdiv(max(0, $this->deposit_cents - $this->container_deposit_cents), $this->pallets) : 0;
    }

    private function isWhole(float $quantity): bool
    {
        return $quantity + 1e-9 >= (float) $this->quantity;
    }

    /**
     * What the line cost the yard, in cents: its base quantity at the cost
     * fixed when it was invoiced. Null when there's no cost to use.
     */
    public function costCents(): ?int
    {
        return $this->unit_cost_cents !== null
            ? (int) round($this->baseQuantity() * (float) $this->unit_cost_cents)
            : null;
    }

    /**
     * The quantity in the product's base unit, which is what stock moves by.
     */
    public function baseQuantity(): float
    {
        return $this->base_quantity !== null
            ? (float) $this->base_quantity
            : (float) $this->quantity * (float) ($this->unit_factor ?: 1);
    }
}
