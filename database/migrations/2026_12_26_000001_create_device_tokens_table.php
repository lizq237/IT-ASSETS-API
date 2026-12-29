<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('device_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            // Al revocar el Bearer de Sanctum se desvincula solo esa sesión.
            $table->foreignId('personal_access_token_id')->unique()
                ->constrained('personal_access_tokens')->cascadeOnDelete();
            $table->text('token')->unique();
            $table->string('platform', 16)->default('android');
            $table->timestamp('last_used_at');
            $table->timestamps();
            $table->index(['organization_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('device_tokens');
    }
};
