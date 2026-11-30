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
        Schema::table('vehicle_variants', function (Blueprint $table) {
            if (!Schema::hasColumn('vehicle_variants', 'gujarat_rto')) {
                $table->decimal('gujarat_rto', 12, 2)->default(0.00)->after('ex_showroom_price');
            }
            if (!Schema::hasColumn('vehicle_variants', 'bh_rto')) {
                $table->decimal('bh_rto', 12, 2)->default(0.00)->after('gujarat_rto');
            }
            if (!Schema::hasColumn('vehicle_variants', 'crtm')) {
                $table->decimal('crtm', 12, 2)->default(0.00)->after('bh_rto');
            }
            if (!Schema::hasColumn('vehicle_variants', 'accessories')) {
                $table->decimal('accessories', 12, 2)->default(0.00)->after('insurance');
            }
            if (!Schema::hasColumn('vehicle_variants', 'amc')) {
                $table->decimal('amc', 12, 2)->default(0.00)->after('accessories');
            }
            if (!Schema::hasColumn('vehicle_variants', 'ms_rewards')) {
                $table->decimal('ms_rewards', 12, 2)->default(0.00)->after('amc');
            }
            if (!Schema::hasColumn('vehicle_variants', 'service_charge')) {
                $table->decimal('service_charge', 12, 2)->default(0.00)->after('ms_rewards');
            }
            if (!Schema::hasColumn('vehicle_variants', 'model_difference')) {
                $table->decimal('model_difference', 12, 2)->default(0.00)->after('service_charge');
            }
            if (!Schema::hasColumn('vehicle_variants', 'transportation')) {
                $table->decimal('transportation', 12, 2)->default(0.00)->after('model_difference');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('vehicle_variants', function (Blueprint $table) {
            $columns = [
                'gujarat_rto',
                'bh_rto',
                'crtm',
                'accessories',
                'amc',
                'ms_rewards',
                'service_charge',
                'model_difference',
                'transportation',
            ];
            $existing = array_filter($columns, fn ($col) => Schema::hasColumn('vehicle_variants', $col));
            if (!empty($existing)) {
                $table->dropColumn($existing);
            }
        });
    }
};
