<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Зони доставки: багатокутник на карті + своя ціна. Поки зон немає — діє стара єдина ціна (таблиця delivery).
        Schema::create('delivery_zones', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('color', 16)->default('#e4572e');
            // [[lat, lng], ...] — одне кільце, без повтору першої точки
            $table->json('polygon');
            $table->unsignedInteger('cost')->default(0);
            // від якої суми кошика доставка безкоштовна; null — завжди платна
            $table->unsignedInteger('free_from')->nullable();
            // мінімальна сума замовлення в цю зону
            $table->unsignedInteger('min_order')->default(0);
            $table->boolean('is_active')->default(true);
            // при перетині зон перемагає та, що вище в списку
            $table->integer('sort_order')->default(0);
            $table->timestamps();
        });

        Schema::table('shop_order', function (Blueprint $table) {
            $table->decimal('customer_lat', 9, 6)->nullable();
            $table->decimal('customer_lng', 9, 6)->nullable();
            $table->foreignId('delivery_zone_id')->nullable()->constrained('delivery_zones')->nullOnDelete();
            $table->unsignedInteger('delivery_cost')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('shop_order', function (Blueprint $table) {
            $table->dropConstrainedForeignId('delivery_zone_id');
            $table->dropColumn(['customer_lat', 'customer_lng', 'delivery_cost']);
        });
        Schema::dropIfExists('delivery_zones');
    }
};
