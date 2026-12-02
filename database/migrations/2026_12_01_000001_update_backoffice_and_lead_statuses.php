<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // 1. Update Receptionist role to Backoffice
        DB::table('users')
            ->whereIn('role', ['Receptionist', 'receptionist'])
            ->update(['role' => 'Backoffice', 'updated_at' => now()]);

        // 2. Rename legacy Deal & Booking / Deal Won in lead_statuses and ensure all active statuses exist
        DB::table('lead_statuses')
            ->whereIn('name', ['Deal & Booking', 'Deal Won'])
            ->update(['name' => 'Booking Done', 'updated_at' => now()]);

        foreach (['New', 'Follow-up', 'Quotation Sent', 'Booking Done', 'Drop', 'Lost'] as $statusName) {
            DB::table('lead_statuses')->updateOrInsert(
                ['name' => $statusName],
                ['status' => 'Active', 'updated_at' => now(), 'created_at' => now()]
            );
        }

        // 3. Standardize existing leads & follow-ups from Deal & Booking / Deal Won -> Booking Done
        DB::table('leads')
            ->whereIn('status_name', ['Deal & Booking', 'Deal Won', 'Deal Won / Booking'])
            ->update(['status_name' => 'Booking Done', 'updated_at' => now()]);

        DB::table('lead_follow_ups')
            ->whereIn('status', ['Deal Won', 'Deal Won / Booking', 'Deal & Booking'])
            ->update(['status' => 'Booking Done', 'updated_at' => now()]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        DB::table('users')
            ->where('role', 'Backoffice')
            ->update(['role' => 'Receptionist', 'updated_at' => now()]);
    }
};
