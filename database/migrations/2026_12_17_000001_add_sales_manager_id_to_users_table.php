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
        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'sales_manager_id')) {
                $table->unsignedBigInteger('sales_manager_id')->nullable()->after('role');
                $table->foreign('sales_manager_id')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
                $table->index('sales_manager_id');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'sales_manager_id')) {
                $table->dropForeign(['sales_manager_id']);
                $table->dropIndex(['sales_manager_id']);
                $table->dropColumn('sales_manager_id');
            }
        });
    }
};
