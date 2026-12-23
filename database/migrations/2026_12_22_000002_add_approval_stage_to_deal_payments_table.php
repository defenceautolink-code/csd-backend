<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deal_payments', function (Blueprint $table) {
            if (!Schema::hasColumn('deal_payments', 'approval_stage')) {
                $table->string('approval_stage', 30)->default('approved')->after('status');
            }
            if (!Schema::hasColumn('deal_payments', 'approval_action_note')) {
                $table->string('approval_action_note', 255)->nullable()->after('approval_stage');
            }
        });
    }

    public function down(): void
    {
        Schema::table('deal_payments', function (Blueprint $table) {
            foreach (['approval_stage', 'approval_action_note'] as $col) {
                if (Schema::hasColumn('deal_payments', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
