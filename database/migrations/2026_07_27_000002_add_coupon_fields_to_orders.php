<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (DB::getDriverName() === 'sqlite') {
            // Adding a foreign key through Blueprint rebuilds the table in SQLite and drops
            // the CHECK that restricts orders.status.
            DB::statement('alter table orders add column promotion_id integer null references promotions(id) on delete restrict');
        } else {
            Schema::table('orders', function (Blueprint $table): void {
                $table->foreignId('promotion_id')->nullable()->after('user_id')->constrained('promotions')->restrictOnDelete();
            });
        }

        Schema::table('orders', function (Blueprint $table): void {
            $table->string('coupon_code', 50)->nullable()->after('subtotal');
            $table->decimal('discount_amount', 10, 2)->default('0.00')->after('coupon_code');
        });
    }

    public function down(): void
    {
        Schema::table('orders', function (Blueprint $table): void {
            $table->dropConstrainedForeignId('promotion_id');
            $table->dropColumn(['coupon_code', 'discount_amount']);
        });
    }
};
