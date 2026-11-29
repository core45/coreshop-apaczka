<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('apaczka_services')) {
            return;
        }

        Schema::create('apaczka_services', function (Blueprint $table): void {
            $table->id();
            $table->string('service_id', 20)->unique();
            $table->string('name');
            $table->string('supplier', 50);
            $table->boolean('domestic')->default(false);
            $table->boolean('pickup_courier')->default(false);
            $table->boolean('door_to_door')->default(false);
            $table->boolean('door_to_point')->default(false);
            $table->boolean('point_to_point')->default(false);
            $table->boolean('point_to_door')->default(false);
            $table->boolean('cod_capable')->default(false);
            $table->boolean('active')->default(true);
            $table->string('points_type', 50)->nullable();
            $table->json('flags')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('apaczka_services');
    }
};
