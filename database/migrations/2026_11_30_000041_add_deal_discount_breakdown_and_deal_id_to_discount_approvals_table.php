<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('deals', function (Blueprint $table) {
            if (!Schema::hasColumn('deals', 'cash_discount')) {
                $table->decimal('cash_discount', 12, 2)->default(0.00)->after('discount_amount');
            }
            if (!Schema::hasColumn('deals', 'accessories_discount')) {
                $table->decimal('accessories_discount', 12, 2)->default(0.00)->after('cash_discount');
            }
            if (!Schema::hasColumn('deals', 'other_discount')) {
                $table->decimal('other_discount', 12, 2)->default(0.00)->after('accessories_discount');
            }
        });

        Schema::table('discount_approvals', function (Blueprint $table) {
            if (!Schema::hasColumn('discount_approvals', 'deal_id')) {
                $table->foreignId('deal_id')->nullable()->after('lead_id')->constrained('deals')->cascadeOnDelete();
            }
            if (!Schema::hasColumn('discount_approvals', 'cash_discount')) {
                $table->decimal('cash_discount', 12, 2)->default(0.00)->after('discount_amount');
            }
            if (!Schema::hasColumn('discount_approvals', 'accessories_discount')) {
                $table->decimal('accessories_discount', 12, 2)->default(0.00)->after('cash_discount');
            }
            if (!Schema::hasColumn('discount_approvals', 'other_discount')) {
                $table->decimal('other_discount', 12, 2)->default(0.00)->after('accessories_discount');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('discount_approvals', function (Blueprint $table) {
            if (Schema::hasColumn('discount_approvals', 'deal_id')) {
                $table->dropForeign(['deal_id']);
                $table->dropColumn('deal_id');
            }
            foreach (['cash_discount', 'accessories_discount', 'other_discount'] as $col) {
                if (Schema::hasColumn('discount_approvals', $col)) {
                    $table->dropColumn($col);
                }
            }
        });

        Schema::table('deals', function (Blueprint $table) {
            foreach (['cash_discount', 'accessories_discount', 'other_discount'] as $col) {
                if (Schema::hasColumn('deals', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
