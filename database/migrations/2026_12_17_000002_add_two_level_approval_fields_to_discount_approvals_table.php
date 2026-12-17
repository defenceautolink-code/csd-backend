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
        Schema::table('discount_approvals', function (Blueprint $table) {
            if (!Schema::hasColumn('discount_approvals', 'sales_manager_id')) {
                $table->unsignedBigInteger('sales_manager_id')->nullable()->after('requested_by');
                $table->foreign('sales_manager_id')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
                $table->index('sales_manager_id');
            }

            if (!Schema::hasColumn('discount_approvals', 'approval_stage')) {
                $table->string('approval_stage', 30)->default('admin_pending')->after('status');
                $table->index('approval_stage');
            }

            if (!Schema::hasColumn('discount_approvals', 'manager_action_by')) {
                $table->unsignedBigInteger('manager_action_by')->nullable()->after('action_by');
                $table->foreign('manager_action_by')
                    ->references('id')
                    ->on('users')
                    ->nullOnDelete();
            }

            if (!Schema::hasColumn('discount_approvals', 'manager_action_at')) {
                $table->timestamp('manager_action_at')->nullable()->after('action_at');
            }

            if (!Schema::hasColumn('discount_approvals', 'manager_remarks')) {
                $table->text('manager_remarks')->nullable()->after('remarks');
            }
        });

        // Backfill existing rows cleanly so existing workflows remain valid
        DB::table('discount_approvals')
            ->where('status', 'approved')
            ->update(['approval_stage' => 'approved']);

        DB::table('discount_approvals')
            ->where('status', 'rejected')
            ->update(['approval_stage' => 'rejected']);

        DB::table('discount_approvals')
            ->where('status', 'pending')
            ->update(['approval_stage' => 'admin_pending']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('discount_approvals', function (Blueprint $table) {
            if (Schema::hasColumn('discount_approvals', 'manager_remarks')) {
                $table->dropColumn('manager_remarks');
            }
            if (Schema::hasColumn('discount_approvals', 'manager_action_at')) {
                $table->dropColumn('manager_action_at');
            }
            if (Schema::hasColumn('discount_approvals', 'manager_action_by')) {
                $table->dropForeign(['manager_action_by']);
                $table->dropColumn('manager_action_by');
            }
            if (Schema::hasColumn('discount_approvals', 'approval_stage')) {
                $table->dropIndex(['approval_stage']);
                $table->dropColumn('approval_stage');
            }
            if (Schema::hasColumn('discount_approvals', 'sales_manager_id')) {
                $table->dropForeign(['sales_manager_id']);
                $table->dropIndex(['sales_manager_id']);
                $table->dropColumn('sales_manager_id');
            }
        });
    }
};
