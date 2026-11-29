<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('apaczka_points')) {
            return;
        }

        Schema::create('apaczka_points', function (Blueprint $table): void {
            $table->id();
            $table->string('points_type', 50);
            $table->string('code', 64);
            $table->string('supplier', 50)->default('');
            $table->string('name')->default('');
            $table->string('street')->default('');
            $table->string('postcode', 20)->default('');
            $table->string('city')->default('');
            $table->char('country_code', 2)->default('PL');
            $table->boolean('cod')->default(false);
            $table->boolean('operating')->default(true);
            $table->timestamp('missing_since')->nullable();
            $table->timestamp('synced_at')->nullable();
            $table->timestamps();

            $table->unique(['points_type', 'code']);
            $table->index(['points_type', 'operating']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('apaczka_points');
    }
};
