<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A discount in rupees on purchase bills, sales invoices and quick bills, posted to its own ledger; and gate passes
 * whose number of bags and weight per bag are not known (they are no longer compulsory).
 */
return new class extends Migration
{
    private const BILLS = ['purchase_bills', 'sales_bills', 'quick_bills'];

    public function up(): void
    {
        foreach (self::BILLS as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->bigInteger('discount_paise')->default(0);
            });
        }
        Schema::table('gate_passes', function (Blueprint $table): void {
            $table->integer('bag_count')->nullable()->change();
            $table->decimal('kg_per_bag', 10, 3)->nullable()->change();
            $table->decimal('total_kg', 14, 3)->nullable()->change();
        });
    }

    public function down(): void
    {
        foreach (self::BILLS as $name) {
            Schema::table($name, function (Blueprint $table): void {
                $table->dropColumn('discount_paise');
            });
        }
    }
};
