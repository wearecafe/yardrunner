<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * When a signed rental changes, staff choose between a new signature and
 * keeping the one they have. Keeping it records the details it was kept
 * for, so only later changes warn again.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('rental_agreements', fn (Blueprint $table) => $table->json('kept_summary')->nullable()->after('summary'));
    }

    public function down(): void
    {
        Schema::table('rental_agreements', fn (Blueprint $table) => $table->dropColumn('kept_summary'));
    }
};
