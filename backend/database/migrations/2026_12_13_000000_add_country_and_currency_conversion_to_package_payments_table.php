<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::table('package_payments', function (Blueprint $table) {
            $table->decimal('original_amount_usd', 12, 2)->nullable()->after('currency');
            $table->decimal('exchange_rate', 14, 6)->nullable()->after('original_amount_usd');
            $table->decimal('conversion_markup_percent', 5, 2)->nullable()->after('exchange_rate');
            $table->decimal('final_amount_inr', 14, 2)->nullable()->after('conversion_markup_percent');
            $table->char('billing_country_code', 2)->nullable()->after('final_amount_inr');
            $table->char('ip_country_code', 2)->nullable()->after('billing_country_code');
        });
    }

    public function down(): void
    {
        Schema::table('package_payments', function (Blueprint $table) {
            $table->dropColumn(['original_amount_usd', 'exchange_rate', 'conversion_markup_percent', 'final_amount_inr', 'billing_country_code', 'ip_country_code']);
        });
    }
};
