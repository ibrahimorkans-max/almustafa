<?php

declare(strict_types=1);

use App\Support\Database\TenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Mill networks: the mill's own internet lines (office, mill, mill server LAN). A sign-in from one of them is
 * trusted for everyone of the mill, whatever the device (App\Domain\Auth\NetworkTrust).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('mill_networks', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('entity_id')->constrained('entities');
            $table->string('cidr', 64);
            $table->string('label', 120);
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->unique(['entity_id', 'cidr']);
        });
        TenantTables::secure(['mill_networks']);
    }

    public function down(): void
    {
        Schema::dropIfExists('mill_networks');
    }
};
