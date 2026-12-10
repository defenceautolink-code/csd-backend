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
        if (!Schema::hasTable('km_settings')) {
            Schema::create('km_settings', function (Blueprint $table) {
                $table->id();
                $table->decimal('per_km_rate', 10, 2)->default(0);
                $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('km_payments')) {
            Schema::create('km_payments', function (Blueprint $table) {
                $table->id();
                $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('user_name', 150)->nullable();
                $table->date('from_date')->nullable();
                $table->date('to_date')->nullable();
                $table->decimal('total_km', 10, 1)->default(0);
                $table->decimal('total_amount', 12, 2)->default(0);
                $table->string('payment_type', 50);
                $table->date('payment_date');
                $table->string('reference_no', 100)->nullable();
                $table->text('remark')->nullable();
                $table->foreignId('paid_by')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
                $table->softDeletes();
            });
        }

        if (Schema::hasTable('km_logs')) {
            Schema::table('km_logs', function (Blueprint $table) {
                if (!Schema::hasColumn('km_logs', 'rate_per_km')) {
                    $table->decimal('rate_per_km', 10, 2)->default(0)->after('km');
                }
                if (!Schema::hasColumn('km_logs', 'amount')) {
                    $table->decimal('amount', 12, 2)->default(0)->after('rate_per_km');
                }
                if (!Schema::hasColumn('km_logs', 'payment_status')) {
                    $table->string('payment_status', 20)->default('unpaid')->index()->after('amount');
                }
                if (!Schema::hasColumn('km_logs', 'km_payment_id')) {
                    $table->foreignId('km_payment_id')->nullable()->after('payment_status')->constrained('km_payments')->nullOnDelete();
                }
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('km_logs')) {
            Schema::table('km_logs', function (Blueprint $table) {
                if (Schema::hasColumn('km_logs', 'km_payment_id')) {
                    $table->dropConstrainedForeignId('km_payment_id');
                }
                if (Schema::hasColumn('km_logs', 'payment_status')) {
                    $table->dropColumn('payment_status');
                }
                if (Schema::hasColumn('km_logs', 'amount')) {
                    $table->dropColumn('amount');
                }
                if (Schema::hasColumn('km_logs', 'rate_per_km')) {
                    $table->dropColumn('rate_per_km');
                }
            });
        }

        Schema::dropIfExists('km_payments');
        Schema::dropIfExists('km_settings');
    }
};
