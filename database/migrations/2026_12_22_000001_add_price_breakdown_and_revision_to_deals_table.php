<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('deals', function (Blueprint $table) {
            if (!Schema::hasColumn('deals', 'price_breakdown')) {
                $table->json('price_breakdown')->nullable()->after('total_amount');
            }
            if (!Schema::hasColumn('deals', 'pending_price_breakdown')) {
                $table->json('pending_price_breakdown')->nullable()->after('price_breakdown');
            }
            if (!Schema::hasColumn('deals', 'price_revision_status')) {
                $table->string('price_revision_status', 30)->default('none')->after('pending_price_breakdown');
            }
            if (!Schema::hasColumn('deals', 'price_revision_requested_by')) {
                $table->unsignedBigInteger('price_revision_requested_by')->nullable()->after('price_revision_status');
            }
            if (!Schema::hasColumn('deals', 'price_revision_manager_id')) {
                $table->unsignedBigInteger('price_revision_manager_id')->nullable()->after('price_revision_requested_by');
            }
            if (!Schema::hasColumn('deals', 'price_revision_reason')) {
                $table->text('price_revision_reason')->nullable()->after('price_revision_manager_id');
            }
            if (!Schema::hasColumn('deals', 'price_revision_action_at')) {
                $table->timestamp('price_revision_action_at')->nullable()->after('price_revision_reason');
            }
        });
    }

    public function down(): void
    {
        Schema::table('deals', function (Blueprint $table) {
            $cols = [
                'price_breakdown',
                'pending_price_breakdown',
                'price_revision_status',
                'price_revision_requested_by',
                'price_revision_manager_id',
                'price_revision_reason',
                'price_revision_action_at',
            ];
            foreach ($cols as $col) {
                if (Schema::hasColumn('deals', $col)) {
                    $table->dropColumn($col);
                }
            }
        });
    }
};
