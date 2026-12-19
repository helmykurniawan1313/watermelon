<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            // 'bank'/'cash'/'e_wallet' are assets; 'credit_card'/'paylater' are liabilities
            // (balance represents amount owed, so it's subtracted from net worth).
            $table->string('type')->default('bank')->after('name');
            // Cutoff day of the billing cycle (1-31) and the day the bill is due each month.
            // Only meaningful for credit_card/paylater accounts.
            $table->unsignedTinyInteger('billing_cycle_day')->nullable()->after('type');
            $table->unsignedTinyInteger('payment_due_day')->nullable()->after('billing_cycle_day');
        });
    }

    public function down(): void
    {
        Schema::table('accounts', function (Blueprint $table) {
            $table->dropColumn(['type', 'billing_cycle_day', 'payment_due_day']);
        });
    }
};
