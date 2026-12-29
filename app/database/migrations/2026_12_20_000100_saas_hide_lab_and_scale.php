<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * SaaS owner panel: allow completely hiding lab tests and weight scale
 * per customer, so a hidden customer sees no related functionality anywhere.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->boolean('hide_lab_tests')->default(false);
            $table->boolean('hide_weight_scale')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('customers', function (Blueprint $table) {
            $table->dropColumn(['hide_lab_tests', 'hide_weight_scale']);
        });
    }
};
