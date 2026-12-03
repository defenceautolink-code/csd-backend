<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasColumn('deals', 'accessories_discount')) {
            Schema::table('deals', function (Blueprint $table) {
                $table->string('accessories_discount', 255)->nullable()->default('0')->change();
            });
            DB::table('deals')
                ->whereIn('accessories_discount', ['0.00', ''])
                ->orWhereNull('accessories_discount')
                ->update(['accessories_discount' => '0']);
        }

        if (Schema::hasColumn('discount_approvals', 'accessories_discount')) {
            Schema::table('discount_approvals', function (Blueprint $table) {
                $table->string('accessories_discount', 255)->nullable()->default('0')->change();
            });
            DB::table('discount_approvals')
                ->whereIn('accessories_discount', ['0.00', ''])
                ->orWhereNull('accessories_discount')
                ->update(['accessories_discount' => '0']);
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('deals', 'accessories_discount')) {
            DB::table('deals')->get(['id', 'accessories_discount'])->each(function ($row) {
                if (!is_numeric($row->accessories_discount)) {
                    DB::table('deals')->where('id', $row->id)->update(['accessories_discount' => '0']);
                }
            });
            Schema::table('deals', function (Blueprint $table) {
                $table->decimal('accessories_discount', 12, 2)->default(0.00)->change();
            });
        }

        if (Schema::hasColumn('discount_approvals', 'accessories_discount')) {
            DB::table('discount_approvals')->get(['id', 'accessories_discount'])->each(function ($row) {
                if (!is_numeric($row->accessories_discount)) {
                    DB::table('discount_approvals')->where('id', $row->id)->update(['accessories_discount' => '0']);
                }
            });
            Schema::table('discount_approvals', function (Blueprint $table) {
                $table->decimal('accessories_discount', 12, 2)->default(0.00)->change();
            });
        }
    }
};
