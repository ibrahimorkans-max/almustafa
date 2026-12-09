<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bardana (bags) and sewing on a sale bill (App\Domain\Sales\QuickBills), one way or the other:
 *  - add: their price is added to the bill;
 *  - weight: their price is taken as product weight — that much less of the first product leaves the godown, the
 *    amount stays the same (`quick_bill_lines.bardana_kg`).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('quick_bills', function (Blueprint $table): void {
            $table->string('bardana_mode', 10)->nullable();            // add | weight
            $table->integer('bardana_bags')->nullable();
            $table->bigInteger('bardana_rate_paise')->default(0);      // one bardana
            $table->bigInteger('sewing_paise')->default(0);            // sewing (silai) charges, all the bags
            $table->bigInteger('bardana_paise')->default(0);           // bags × price + sewing
            $table->decimal('bardana_kg', 15, 3)->nullable();          // the weight that price is worth (mode weight)
        });
        Schema::table('quick_bill_lines', function (Blueprint $table): void {
            $table->decimal('bardana_kg', 15, 3)->default(0);          // product kept back for the bardana
        });
    }

    public function down(): void
    {
        Schema::table('quick_bill_lines', function (Blueprint $table): void {
            $table->dropColumn('bardana_kg');
        });
        Schema::table('quick_bills', function (Blueprint $table): void {
            $table->dropColumn(['bardana_mode', 'bardana_bags', 'bardana_rate_paise', 'sewing_paise', 'bardana_paise', 'bardana_kg']);
        });
    }
};
