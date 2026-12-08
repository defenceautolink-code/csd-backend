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
        if (Schema::hasTable('expenses') && !Schema::hasColumn('expenses', 'pay_by')) {
            Schema::table('expenses', function (Blueprint $table) {
                $table->string('pay_by', 150)->nullable()->after('description');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('expenses') && Schema::hasColumn('expenses', 'pay_by')) {
            Schema::table('expenses', function (Blueprint $table) {
                $table->dropColumn('pay_by');
            });
        }
    }
};
