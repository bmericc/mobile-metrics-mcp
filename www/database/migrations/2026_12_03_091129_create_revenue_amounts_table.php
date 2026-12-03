<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('store_accounts', function (Blueprint $table) {
            $table->boolean('revenue_enabled')->default(false);
        });

        Schema::create('revenue_amounts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('raw_report_id')->constrained()->cascadeOnDelete();
            $table->foreignId('store_app_id')->constrained()->cascadeOnDelete();
            $table->char('currency', 3);
            $table->char('country', 2)->default('');
            // SQLite converts DECIMAL values to float. Preserve exact decimal amounts on both databases.
            $table->string('amount', 32);
            $table->unique(['raw_report_id', 'store_app_id', 'currency', 'country'], 'revenue_amounts_report_app_currency_country');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('revenue_amounts');

        Schema::table('store_accounts', function (Blueprint $table) {
            $table->dropColumn('revenue_enabled');
        });
    }
};
