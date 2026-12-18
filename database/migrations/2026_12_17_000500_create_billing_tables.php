<?php

use App\Support\Database\Columns;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // One row per branch and year; locked with SELECT ... FOR UPDATE when an
        // invoice number is issued so numbers never repeat (SPEC 5, Invoice).
        Schema::create('invoice_sequences', function (Blueprint $table) {
            Columns::id($table);
            $table->timestamps();
            $table->foreignUlid('branch_id')->constrained('branches');
            $table->unsignedSmallInteger('year');
            $table->unsignedInteger('last_number')->default(0);
            $table->unique(['branch_id', 'year']);
        });

        Schema::create('invoices', function (Blueprint $table) {
            Columns::standard($table, imported: true);
            $table->foreignUlid('branch_id')->constrained('branches');
            $table->string('number', 40)->nullable(); // assigned when finalised; imported keep theirs
            $table->dateTime('issued_at')->nullable();
            $table->foreignUlid('owner_id')->constrained('owners');
            $table->foreignUlid('pet_id')->nullable()->constrained('pets');
            $table->foreignUlid('visit_id')->nullable()->constrained('visits');
            $table->bigInteger('subtotal')->default(0); // all money in centavos
            $table->bigInteger('discount_total')->default(0);
            $table->bigInteger('vat_amount')->default(0);
            $table->bigInteger('total')->default(0);
            $table->bigInteger('amount_paid')->default(0);
            $table->bigInteger('balance')->default(0);
            $table->string('status', 15)->default('DRAFT');
            $table->string('void_reason')->nullable();
            $table->foreignUlid('voided_by_id')->nullable()->constrained('users');
            $table->boolean('imported')->default(false);

            $table->unique(['branch_id', 'number']);
            $table->index(['owner_id', 'issued_at']);
            $table->index(['status', 'issued_at']);
        });

        Schema::create('invoice_lines', function (Blueprint $table) {
            Columns::standard($table, imported: true);
            $table->foreignUlid('invoice_id')->constrained('invoices');
            $table->string('source_type', 10);
            $table->ulid('source_id')->nullable();
            $table->foreignUlid('pet_id')->nullable()->constrained('pets');
            $table->string('description');
            $table->decimal('quantity', 12, 3)->default(1);
            $table->bigInteger('unit_price'); // centavos
            $table->bigInteger('discount')->default(0);
            $table->bigInteger('line_total');
        });

        Schema::create('discount_approvals', function (Blueprint $table) {
            Columns::standard($table);
            $table->foreignUlid('invoice_id')->constrained('invoices');
            $table->foreignUlid('requested_by_id')->constrained('users');
            $table->foreignUlid('approved_by_id')->nullable()->constrained('users');
            $table->bigInteger('amount');
            $table->string('status', 10)->default('PENDING')->index();
        });

        Schema::create('payments', function (Blueprint $table) {
            Columns::standard($table, imported: true);
            $table->foreignUlid('invoice_id')->constrained('invoices');
            $table->dateTime('paid_at');
            $table->bigInteger('amount');
            $table->string('method', 15);
            $table->string('reference', 100)->nullable();
            $table->foreignUlid('received_by_id')->nullable()->constrained('users');
            $table->index(['paid_at', 'method']);
        });

        Schema::create('refunds', function (Blueprint $table) {
            Columns::standard($table);
            $table->foreignUlid('payment_id')->constrained('payments');
            $table->bigInteger('amount');
            $table->string('reason');
            $table->foreignUlid('approved_by_id')->nullable()->constrained('users');
            $table->timestamp('refunded_at')->nullable();
        });

        Schema::create('data_requests', function (Blueprint $table) {
            Columns::standard($table);
            $table->foreignUlid('owner_id')->constrained('owners');
            $table->string('type', 15);
            $table->string('status', 15)->default('OPEN');
            $table->foreignUlid('handled_by_id')->nullable()->constrained('users');
            $table->text('notes')->nullable();
            $table->timestamp('completed_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('data_requests');
        Schema::dropIfExists('refunds');
        Schema::dropIfExists('payments');
        Schema::dropIfExists('discount_approvals');
        Schema::dropIfExists('invoice_lines');
        Schema::dropIfExists('invoices');
        Schema::dropIfExists('invoice_sequences');
    }
};
