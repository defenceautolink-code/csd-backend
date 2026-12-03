<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Preserve follow-up and call recording history when a user is permanently deleted
     * by converting user_id to nullable with ON DELETE SET NULL.
     */
    public function up(): void
    {
        foreach (['lead_follow_ups', 'call_recordings'] as $tableName) {
            if (!Schema::hasTable($tableName) || !Schema::hasColumn($tableName, 'user_id')) {
                continue;
            }

            $foreignKeys = Schema::getForeignKeys($tableName);
            $userFks = array_filter(
                $foreignKeys,
                fn ($fk) => in_array('user_id', $fk['columns'] ?? [], true)
            );

            Schema::table($tableName, function (Blueprint $table) use ($userFks) {
                foreach ($userFks as $fk) {
                    if (!empty($fk['name'])) {
                        $table->dropForeign($fk['name']);
                    }
                }
                $table->unsignedBigInteger('user_id')->nullable()->change();
            });

            // Clean up any orphaned user_id references before attaching SET NULL foreign key
            if (Schema::hasTable('users')) {
                DB::table($tableName)
                    ->whereNotNull('user_id')
                    ->whereNotIn('user_id', DB::table('users')->select('id'))
                    ->update(['user_id' => null]);

                Schema::table($tableName, function (Blueprint $table) {
                    $table->foreign('user_id')->references('id')->on('users')->nullOnDelete();
                });
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        foreach (['lead_follow_ups', 'call_recordings'] as $tableName) {
            if (!Schema::hasTable($tableName) || !Schema::hasColumn($tableName, 'user_id')) {
                continue;
            }

            $foreignKeys = Schema::getForeignKeys($tableName);
            $userFks = array_filter(
                $foreignKeys,
                fn ($fk) => in_array('user_id', $fk['columns'] ?? [], true)
            );

            Schema::table($tableName, function (Blueprint $table) use ($userFks) {
                foreach ($userFks as $fk) {
                    if (!empty($fk['name'])) {
                        $table->dropForeign($fk['name']);
                    }
                }
            });
        }
    }
};
