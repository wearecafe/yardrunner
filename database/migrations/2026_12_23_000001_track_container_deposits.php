<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Container deposits (bulk bags) kept apart from pallet deposits on each
 * order line, with how many containers have come back, so a return can
 * credit exactly what was charged.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('order_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('container_deposit_cents')->default(0)->after('deposit_cents');
            $table->decimal('returned_containers', 12, 3)->default(0)->after('returned_quantity');
        });

        Schema::table('credit_note_lines', function (Blueprint $table) {
            $table->unsignedBigInteger('deposit_cents')->default(0)->after('tax_cents');
        });

        // Lines that shipped on no pallets carry only a container deposit;
        // otherwise it's the unit's deposit for the quantity, up to what was
        // charged. Rental deposits are something else.
        DB::table('order_lines')
            ->join('orders', 'orders.id', '=', 'order_lines.order_id')
            ->leftJoin('product_units', 'product_units.id', '=', 'order_lines.product_unit_id')
            ->where('orders.type', 'sale')
            ->where('order_lines.deposit_cents', '>', 0)
            ->select('order_lines.id', 'order_lines.quantity', 'order_lines.pallets', 'order_lines.deposit_cents', 'product_units.deposit_cents as unit_deposit')
            ->orderBy('order_lines.id')
            ->chunk(500, function ($lines) {
                foreach ($lines as $line) {
                    $container = $line->pallets > 0
                        ? min((int) $line->deposit_cents, (int) round((float) $line->quantity * (int) $line->unit_deposit))
                        : (int) $line->deposit_cents;

                    if ($container > 0) {
                        DB::table('order_lines')->where('id', $line->id)->update(['container_deposit_cents' => $container]);
                    }
                }
            });
    }

    public function down(): void
    {
        Schema::table('credit_note_lines', fn (Blueprint $table) => $table->dropColumn('deposit_cents'));
        Schema::table('order_lines', fn (Blueprint $table) => $table->dropColumn(['container_deposit_cents', 'returned_containers']));
    }
};
