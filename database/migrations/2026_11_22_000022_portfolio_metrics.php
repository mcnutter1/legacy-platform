<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('holdings', function (Blueprint $t) {
            $t->json('metrics')->nullable();
        });
        Schema::create('portfolio_metrics', function (Blueprint $t) {
            $t->root();
            $t->wsRef('account_id', 'accounts', false);
            $t->ulid('connection_id')->nullable();
            $t->date('as_of');
            $t->money('market_value')->nullable();
            $t->money('cost_basis')->nullable();
            $t->money('total_return')->nullable();
            $t->decimal('total_return_pct', 12, 6)->nullable();
            $t->money('price_gain')->nullable();
            $t->money('realized_gain')->nullable();
            $t->money('dividends_received')->nullable();
            $t->money('dividend_forecast_1y')->nullable();
            $t->decimal('dividend_yield', 12, 6)->nullable();
            $t->money('daily_change')->nullable();
            $t->decimal('daily_change_pct', 12, 6)->nullable();
            $t->money('cash')->nullable();
            $t->json('returns')->nullable();
            $t->json('dividends_monthly')->nullable();
            $t->json('dividends_forecast')->nullable();
            $t->json('dividends_by_ticker')->nullable();
            $t->tracking();
            $t->unique(['account_id', 'as_of']);
        });
    }

    public function down(): void {}
};
