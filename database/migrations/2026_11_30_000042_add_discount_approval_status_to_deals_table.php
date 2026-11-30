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
        if (!Schema::hasColumn('deals', 'discount_approval_status')) {
            Schema::table('deals', function (Blueprint $table) {
                $table->string('discount_approval_status', 30)->default('none')->after('other_discount');
            });
        }

        // Backfill legacy deals where discount status was stored inside deal_status
        DB::table('deals')
            ->where('deal_status', 'discount_pending')
            ->update([
                'discount_approval_status' => 'pending',
                'deal_status' => 'booking_confirmed',
            ]);

        $rejectedDeals = DB::table('deals')
            ->where('deal_status', 'discount_rejected')
            ->get();

        foreach ($rejectedDeals as $d) {
            $totalAmount = (float) ($d->total_amount ?? 0);
            $totalPaid = (float) ($d->total_paid ?? 0);
            $balanceDue = max(0.0, $totalAmount - $totalPaid);
            $paymentStatus = $totalPaid <= 0
                ? 'unpaid'
                : ($totalPaid >= $totalAmount && $totalAmount > 0 ? ($totalPaid > $totalAmount ? 'overpaid' : 'paid') : 'partially_paid');

            DB::table('deals')
                ->where('id', $d->id)
                ->update([
                    'discount_approval_status' => 'rejected',
                    'deal_status' => 'booking_confirmed',
                    'discount_amount' => 0.00,
                    'cash_discount' => 0.00,
                    'accessories_discount' => 0.00,
                    'other_discount' => 0.00,
                    'net_amount' => $totalAmount,
                    'balance_due' => $balanceDue,
                    'payment_status' => $paymentStatus,
                ]);
        }

        DB::table('deals')
            ->where('discount_approval_status', 'none')
            ->where('discount_amount', '>', 0)
            ->update(['discount_approval_status' => 'approved']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasColumn('deals', 'discount_approval_status')) {
            Schema::table('deals', function (Blueprint $table) {
                $table->dropColumn('discount_approval_status');
            });
        }
    }
};
