<?php

use App\Support\Database\Columns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('inventory_items', function (Blueprint $table) {
            Columns::standard($table);
            $table->foreignUlid('branch_id')->constrained('branches');
            $table->string('name');
            $table->string('category', 15);
            $table->string('unit', 30);
            $table->decimal('strength_value', 12, 4)->nullable();
            $table->string('strength_unit', 30)->nullable();
            $table->decimal('dose_mg_per_kg_min', 10, 4)->nullable();
            $table->decimal('dose_mg_per_kg_max', 10, 4)->nullable();
            $table->unsignedBigInteger('cost_price')->default(0); // centavos
            $table->unsignedBigInteger('selling_price')->default(0); // centavos
            $table->decimal('reorder_level', 12, 3)->default(0);
            $table->string('supplier')->nullable();
            $table->boolean('is_controlled')->default(false);
            $table->boolean('active')->default(true);
            $table->index(['branch_id', 'category', 'active']);
        });

        Schema::create('stock_batches', function (Blueprint $table) {
            Columns::standard($table);
            $table->foreignUlid('item_id')->constrained('inventory_items');
            $table->string('lot_number', 50)->nullable();
            $table->date('expiry_date')->nullable();
            $table->decimal('quantity_on_hand', 12, 3)->default(0);
            $table->dateTime('received_at');
            $table->unsignedBigInteger('cost_price')->default(0); // centavos
            $table->index(['item_id', 'expiry_date']);
        });

        Schema::create('vaccine_products', function (Blueprint $table) {
            Columns::standard($table);
            $table->string('name');
            $table->string('manufacturer')->nullable();
            $table->string('species', 10)->nullable();
            $table->string('kind', 15);
            $table->unsignedSmallInteger('default_interval_days')->nullable();
            $table->foreignUlid('inventory_item_id')->nullable()->constrained('inventory_items');
        });

        Schema::create('care_records', function (Blueprint $table) {
            Columns::standard($table, imported: true);
            $table->foreignUlid('pet_id')->constrained('pets');
            $table->foreignUlid('visit_id')->nullable()->constrained('visits');
            $table->foreignUlid('vaccine_product_id')->nullable()->constrained('vaccine_products');
            $table->string('kind', 15);
            $table->string('lot_number', 50)->nullable();
            $table->date('expiry_date')->nullable();
            $table->date('given_at');
            $table->foreignUlid('given_by_id')->nullable()->constrained('users');
            $table->date('next_due_date')->nullable()->index();
            $table->boolean('no_follow_up')->default(false);
            $table->string('follow_up_reason')->nullable();
            $table->index(['pet_id', 'kind', 'given_at']);
        });

        Schema::create('prescriptions', function (Blueprint $table) {
            Columns::standard($table);
            $table->foreignUlid('visit_id')->nullable()->constrained('visits');
            $table->foreignUlid('pet_id')->constrained('pets');
            $table->foreignUlid('vet_id')->constrained('users');
            $table->foreignUlid('item_id')->constrained('inventory_items');
            $table->decimal('weight_used_kg', 7, 3)->nullable();
            $table->decimal('suggested_dose', 12, 4)->nullable();
            $table->decimal('dose', 12, 4);
            $table->string('dose_unit', 20);
            $table->string('frequency', 100);
            $table->string('route', 50)->nullable();
            $table->unsignedSmallInteger('duration_days')->nullable();
            $table->decimal('quantity', 12, 3);
            $table->text('instructions')->nullable();
            $table->timestamp('dispensed_at')->nullable();
            $table->foreignUlid('dispensed_by_id')->nullable()->constrained('users');
            $table->index(['pet_id', 'created_at']);
        });

        Schema::create('stock_movements', function (Blueprint $table) {
            Columns::id($table);
            Columns::audit($table);
            $table->foreignUlid('item_id')->constrained('inventory_items');
            $table->foreignUlid('batch_id')->nullable()->constrained('stock_batches');
            $table->string('type', 15);
            $table->decimal('quantity', 12, 3);
            $table->string('reason')->nullable();
            $table->foreignUlid('visit_id')->nullable()->constrained('visits');
            $table->foreignUlid('prescription_id')->nullable()->constrained('prescriptions');
            $table->foreignUlid('user_id')->nullable()->constrained('users');
            $table->ulid('import_run_id')->nullable();
            $table->index(['item_id', 'created_at']);
        });

        // Append only (database trigger added in the access log migration).
        Schema::create('controlled_drug_logs', function (Blueprint $table) {
            Columns::id($table);
            Columns::audit($table);
            $table->foreignUlid('item_id')->constrained('inventory_items');
            $table->foreignUlid('batch_id')->nullable()->constrained('stock_batches');
            $table->decimal('quantity', 12, 3);
            $table->foreignUlid('pet_id')->nullable()->constrained('pets');
            $table->foreignUlid('visit_id')->nullable()->constrained('visits');
            $table->foreignUlid('used_by_id')->constrained('users');
            $table->string('reason')->nullable();
            $table->decimal('balance_after', 12, 3);
            $table->index(['item_id', 'created_at']);
        });

        Schema::create('reminders', function (Blueprint $table) {
            Columns::standard($table);
            $table->foreignUlid('owner_id')->constrained('owners');
            $table->foreignUlid('pet_id')->nullable()->constrained('pets');
            $table->string('kind', 25);
            $table->ulid('related_id')->nullable(); // care_record, appointment or booking_request
            $table->smallInteger('offset_days')->nullable();
            $table->string('channel', 10);
            $table->dateTime('scheduled_for');
            $table->string('status', 15);
            $table->timestamp('sent_at')->nullable();
            $table->string('provider_message_id', 100)->nullable()->index();
            $table->string('provider_status', 50)->nullable();
            $table->unsignedSmallInteger('credits')->nullable();
            $table->text('error')->nullable();
            $table->unsignedSmallInteger('attempts')->default(0);
            $table->char('response_token_hash', 64)->nullable()->unique();
            $table->string('response_status', 25)->default('NONE');
            $table->timestamp('responded_at')->nullable();
            $table->foreignUlid('handled_by_id')->nullable()->constrained('users');

            $table->index(['status', 'scheduled_for']);
            $table->index(['owner_id', 'kind']);
            $table->index(['related_id', 'kind']);
        });

        Schema::table('booking_requests', function (Blueprint $table) {
            $table->foreign('reminder_id')->references('id')->on('reminders');
        });
    }

    public function down(): void
    {
        Schema::table('booking_requests', function (Blueprint $table) {
            $table->dropForeign(['reminder_id']);
        });
        Schema::dropIfExists('reminders');
        Schema::dropIfExists('controlled_drug_logs');
        Schema::dropIfExists('stock_movements');
        Schema::dropIfExists('prescriptions');
        Schema::dropIfExists('care_records');
        Schema::dropIfExists('vaccine_products');
        Schema::dropIfExists('stock_batches');
        Schema::dropIfExists('inventory_items');
    }
};
