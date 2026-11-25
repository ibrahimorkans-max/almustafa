<?php

declare(strict_types=1);

use App\Support\Database\TenantTables;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Production, godowns and stock movement (docs/production-godowns.md):
 *  - godown types a mill defines itself, and more about each godown (responsible person, allowed products);
 *  - a default destination godown per product;
 *  - paddy lots: every paddy receipt is a lot (supplier, moisture, quality) and each stock ledger row
 *    carries the lot it moved, so every kg is traceable from the gate to the batch that milled it;
 *  - stock movements between godowns with approval, dispatch (into transit), partial receipt and
 *    discrepancies that stay open until an approver writes them off or sends them back;
 *  - production batches that are planned, approved, entered (inputs, outputs, moisture loss) and only
 *    then posted to stock in one transaction; reversals by a second person; batch costs.
 * The stock ledger stays the single source of every quantity. Nothing existing is removed.
 */
return new class extends Migration
{
    private const TABLES = [
        'godown_types', 'paddy_lots', 'stock_movements', 'stock_movement_items', 'stock_movement_receipts',
        'production_batch_lines', 'production_batch_costs',
    ];

    private const APPEND_ONLY = ['stock_movement_receipts'];

    public function up(): void
    {
        Schema::create('godown_types', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('entity_id')->constrained('entities');
            $table->string('code', 30);
            $table->string('name', 80);
            $table->text('description')->nullable();
            $table->string('status', 16)->default('active');
            $table->uuid('created_by')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['entity_id', 'code']);
        });

        Schema::table('godowns', function (Blueprint $table) {
            $table->string('type', 30)->default('godown')->change();
            $table->text('description')->nullable();
            $table->string('responsible_person', 120)->nullable();
            $table->string('contact_number', 30)->nullable();
            $table->json('allowed_categories')->nullable();   // null = any product
            $table->boolean('is_system')->default(false);     // the mill's "In transit" godown
        });

        Schema::table('products', function (Blueprint $table) {
            $table->foreignUuid('default_godown_id')->nullable()->constrained('godowns');
        });

        Schema::create('paddy_lots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('entity_id')->constrained('entities');
            $table->string('number', 40);
            $table->foreignUuid('product_id')->constrained('products');
            $table->foreignUuid('party_id')->nullable()->constrained('parties');
            $table->uuid('gate_entry_id')->nullable();
            $table->uuid('paddy_stock_entry_id')->nullable();
            $table->uuid('sauda_id')->nullable();
            $table->foreignUuid('godown_id')->constrained('godowns');   // where it was first stored
            $table->decimal('received_kg', 15, 3);
            $table->decimal('moisture_percent', 5, 2)->nullable();
            $table->string('quality', 60)->nullable();
            $table->string('vehicle_number', 30)->nullable();
            $table->bigInteger('rate_paise_per_kg')->nullable();
            $table->dateTime('received_at');
            $table->text('remarks')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->unique(['entity_id', 'number']);
            $table->unique(['entity_id', 'gate_entry_id']);
            $table->unique(['entity_id', 'paddy_stock_entry_id']);
            $table->index(['entity_id', 'product_id', 'received_at']);
        });

        Schema::table('stock_ledger', function (Blueprint $table) {
            $table->uuid('lot_id')->nullable();
            $table->index(['lot_id', 'godown_id']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('entity_id')->constrained('entities');
            $table->string('number', 40);
            $table->date('movement_date');
            $table->foreignUuid('from_godown_id')->constrained('godowns');
            $table->foreignUuid('to_godown_id')->constrained('godowns');
            // draft | pending_approval | approved | dispatched | partially_received | received | rejected | cancelled
            $table->string('status', 20)->default('draft');
            $table->string('reason', 160)->nullable();
            $table->text('remarks')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->uuid('dispatched_by')->nullable();
            $table->dateTime('dispatched_at')->nullable();
            $table->uuid('received_by')->nullable();
            $table->dateTime('received_at')->nullable();
            $table->uuid('created_by')->nullable();
            $table->unsignedInteger('version')->default(1);
            $table->timestamps();
            $table->unique(['entity_id', 'number']);
            $table->index(['entity_id', 'status']);
        });

        Schema::create('stock_movement_items', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('entity_id')->constrained('entities');
            $table->foreignUuid('stock_movement_id')->constrained('stock_movements')->cascadeOnDelete();
            $table->foreignUuid('product_id')->constrained('products');
            $table->foreignUuid('lot_id')->nullable()->constrained('paddy_lots');
            $table->decimal('quantity_kg', 15, 3);                    // requested
            $table->decimal('dispatched_kg', 15, 3)->default(0);
            $table->decimal('received_kg', 15, 3)->default(0);       // good stock into the destination
            $table->decimal('damaged_kg', 15, 3)->default(0);        // arrived damaged: held in transit for a decision
            $table->decimal('shortage_kg', 15, 3)->default(0);       // declared missing when receiving was closed
            // none | open | written_off | returned | accepted
            $table->string('discrepancy_status', 16)->default('none');
            $table->text('discrepancy_note')->nullable();
            $table->uuid('resolved_by')->nullable();
            $table->dateTime('resolved_at')->nullable();
            $table->text('note')->nullable();
            $table->timestamps();
        });

        Schema::create('stock_movement_receipts', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('entity_id')->constrained('entities');
            $table->foreignUuid('stock_movement_id')->constrained('stock_movements');
            $table->foreignUuid('stock_movement_item_id')->constrained('stock_movement_items');
            $table->decimal('received_kg', 15, 3);
            $table->decimal('damaged_kg', 15, 3)->default(0);
            $table->text('note')->nullable();
            $table->uuid('created_by')->nullable();
            $table->dateTime('created_at', 3);
        });

        Schema::table('production_batches', function (Blueprint $table) {
            // direct: every log moves stock at once (the original way). staged: lines are entered and
            // the whole batch is posted to stock after approval.
            $table->string('workflow', 10)->default('direct');
            $table->string('shift', 30)->nullable();
            $table->string('machine', 60)->nullable();
            $table->foreignUuid('operator_login_account_id')->nullable()->constrained('login_accounts');
            $table->decimal('moisture_percent', 5, 2)->nullable();
            $table->foreignUuid('source_godown_id')->nullable()->constrained('godowns');
            $table->foreignUuid('floor_godown_id')->nullable()->constrained('godowns');
            $table->dateTime('started_at')->nullable();
            $table->dateTime('ended_at')->nullable();
            $table->dateTime('submitted_at')->nullable();
            $table->uuid('approved_by')->nullable();
            $table->dateTime('approved_at')->nullable();
            $table->text('decision_note')->nullable();
            $table->dateTime('completed_at')->nullable();
            $table->uuid('posted_by')->nullable();
            $table->dateTime('posted_at')->nullable();
            $table->text('loss_note')->nullable();                   // why a loss above the limit was accepted
            $table->uuid('reversal_requested_by')->nullable();
            $table->dateTime('reversal_requested_at')->nullable();
            $table->text('reversal_reason')->nullable();
            $table->uuid('reversed_by')->nullable();
            $table->dateTime('reversed_at')->nullable();
        });

        Schema::create('production_batch_lines', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('entity_id')->constrained('entities');
            $table->foreignUuid('batch_id')->constrained('production_batches')->cascadeOnDelete();
            $table->string('kind', 16);                               // input | output | moisture_loss
            $table->foreignUuid('product_id')->nullable()->constrained('products');
            $table->foreignUuid('godown_id')->nullable()->constrained('godowns');
            $table->foreignUuid('lot_id')->nullable()->constrained('paddy_lots');
            $table->decimal('quantity_kg', 15, 3);
            $table->string('grade', 40)->nullable();
            $table->text('quality_remarks')->nullable();
            $table->text('note')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
            $table->index(['batch_id', 'kind']);
        });

        Schema::create('production_batch_costs', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('entity_id')->constrained('entities');
            $table->foreignUuid('batch_id')->constrained('production_batches')->cascadeOnDelete();
            // labour | electricity | machinery | processing | packaging | other
            $table->string('kind', 16);
            $table->bigInteger('amount_paise');
            $table->text('note')->nullable();
            $table->uuid('created_by')->nullable();
            $table->timestamps();
        });

        TenantTables::secure(self::TABLES, self::APPEND_ONLY);
    }

    public function down(): void
    {
        TenantTables::dropTriggers(self::APPEND_ONLY);
        foreach (['production_batch_costs', 'production_batch_lines', 'stock_movement_receipts', 'stock_movement_items', 'stock_movements'] as $t) {
            Schema::dropIfExists($t);
        }
        Schema::table('production_batches', function (Blueprint $table) {
            $table->dropConstrainedForeignId('operator_login_account_id');
            $table->dropConstrainedForeignId('source_godown_id');
            $table->dropConstrainedForeignId('floor_godown_id');
            $table->dropColumn(['workflow', 'shift', 'machine', 'moisture_percent', 'started_at', 'ended_at', 'submitted_at', 'approved_by', 'approved_at',
                'decision_note', 'completed_at', 'posted_by', 'posted_at', 'loss_note', 'reversal_requested_by', 'reversal_requested_at', 'reversal_reason',
                'reversed_by', 'reversed_at']);
        });
        Schema::table('stock_ledger', function (Blueprint $table) {
            $table->dropIndex(['lot_id', 'godown_id']);
            $table->dropColumn('lot_id');
        });
        Schema::dropIfExists('paddy_lots');
        Schema::table('products', function (Blueprint $table) {
            $table->dropConstrainedForeignId('default_godown_id');
        });
        Schema::table('godowns', function (Blueprint $table) {
            $table->dropColumn(['description', 'responsible_person', 'contact_number', 'allowed_categories', 'is_system']);
        });
        Schema::dropIfExists('godown_types');
    }
};
