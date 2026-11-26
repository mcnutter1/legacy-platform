<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** Potential purchases modeled before (or instead of) buying: public-record facts plus financing and rental assumptions. */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('property_scenarios', function (Blueprint $t) {
            $t->root();
            $t->string('name', 160);
            $t->string('status', 16)->default('exploring');
            $t->string('use', 24)->default('personal');
            $t->money('price');
            $t->string('address_line')->nullable();
            $t->string('city', 120)->nullable();
            $t->string('state', 32)->nullable();
            $t->string('postal_code', 16)->nullable();
            $t->string('normalized_address')->nullable();
            $t->string('county', 64)->nullable();
            $t->string('municipality', 120)->nullable();
            $t->string('mun_code', 8)->nullable();
            $t->string('block', 16)->nullable();
            $t->string('lot', 16)->nullable();
            $t->string('qualifier', 16)->nullable();
            $t->string('parcel_pin', 40)->nullable();
            $t->decimal('latitude', 24, 8)->nullable();
            $t->decimal('longitude', 24, 8)->nullable();
            $t->string('property_class', 8)->nullable();
            $t->unsignedSmallInteger('year_built')->nullable();
            $t->unsignedInteger('living_area_sqft')->nullable();
            $t->decimal('bedrooms', 6, 1)->nullable();
            $t->decimal('bathrooms', 6, 1)->nullable();
            $t->decimal('lot_acres', 12, 4)->nullable();
            $t->money('assessed_land');
            $t->money('assessed_improvement');
            $t->money('assessed_total');
            $t->money('annual_property_tax');
            $t->money('last_sale_price');
            $t->date('last_sale_date')->nullable();
            $t->money('estimated_value');
            $t->string('estimate_source', 120)->nullable();
            $t->string('listing_url', 500)->nullable();
            $t->string('records_source', 120)->nullable();
            $t->dateTime('records_refreshed_at')->nullable();
            $t->json('assumptions')->nullable();
            $t->wsRef('property_id', 'properties');
            $t->text('notes')->nullable();
            $t->tracking();
            $t->index(['workspace_id', 'status']);
        });
    }

    public function down(): void {}
};
