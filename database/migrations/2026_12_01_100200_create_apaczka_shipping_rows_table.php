<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('apaczka_shipping_rows')) {
            return;
        }

        Schema::create('apaczka_shipping_rows', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('shipping_id')->unique()->constrained('shippings')->cascadeOnDelete();
            // Minor units of the shop's main currency.
            $table->unsignedInteger('markup_fixed')->default(0);
            $table->decimal('markup_percent', 5, 2)->default(0);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('apaczka_shipping_rows');
    }
};
