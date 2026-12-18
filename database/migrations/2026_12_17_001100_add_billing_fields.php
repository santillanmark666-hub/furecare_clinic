<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Milestone 6 (SPEC 6.7): invoice lines remember which stock item they sell and
 * whether its stock was already taken (prescriptions and vaccines take it when
 * dispensed; items added at the counter take it when the invoice is finalised).
 * Lab panels get a price so they can flow into the invoice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->foreignUlid('item_id')->nullable()->after('source_id')->constrained('inventory_items');
            $table->boolean('stock_deducted')->default(false)->after('line_total');
            $table->index(['invoice_id', 'source_id']);
        });

        Schema::table('lab_panel_templates', function (Blueprint $table) {
            $table->unsignedBigInteger('price')->default(0)->after('name'); // centavos
        });

        Schema::table('discount_approvals', function (Blueprint $table) {
            $table->string('reason')->nullable()->after('amount');
            $table->timestamp('decided_at')->nullable()->after('status');
        });
    }

    public function down(): void
    {
        Schema::table('discount_approvals', function (Blueprint $table) {
            $table->dropColumn(['reason', 'decided_at']);
        });
        Schema::table('lab_panel_templates', function (Blueprint $table) {
            $table->dropColumn('price');
        });
        Schema::table('invoice_lines', function (Blueprint $table) {
            $table->dropIndex(['invoice_id', 'source_id']);
            $table->dropConstrainedForeignId('item_id');
            $table->dropColumn('stock_deducted');
        });
    }
};
