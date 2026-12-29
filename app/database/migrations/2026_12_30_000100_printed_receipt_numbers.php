<?php

declare(strict_types=1);

use App\Support\Database\TenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The number printed on the mill's own paper receipt book, kept beside the system's number of a payment, gate pass,
 * bill or voucher (a table of its own: gate passes and vouchers never change once written). And a date typed on a gate pass.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('printed_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('entity_id')->constrained('entities');
            $table->string('subject_type', 40);      // table of the record
            $table->uuid('subject_id');
            $table->string('number', 40);
            $table->uuid('created_by')->nullable();
            $table->timestamps(3);
            $table->unique(['subject_type', 'subject_id']);
            $table->index(['entity_id', 'subject_type', 'number']);
        });
        TenantTables::secure(['printed_receipts']);

        Schema::table('gate_passes', fn (Blueprint $table) => $table->date('pass_date')->nullable());   // null: the day it was issued
    }

    public function down(): void
    {
        Schema::table('gate_passes', fn (Blueprint $table) => $table->dropColumn('pass_date'));
        Schema::dropIfExists('printed_receipts');
    }
};
