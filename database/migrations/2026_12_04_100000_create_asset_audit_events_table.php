<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('asset_audit_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('organization_id')->constrained()->cascadeOnDelete();
            $table->foreignId('asset_id')->constrained('assets')->cascadeOnDelete();
            // Se conserva el nombre aunque se elimine la cuenta del ejecutor.
            $table->unsignedBigInteger('actor_id')->nullable();
            $table->string('actor_name')->nullable();
            $table->string('type', 40);
            $table->text('description');
            $table->timestamp('occurred_at');
            $table->index(['organization_id', 'asset_id', 'occurred_at'], 'asset_audit_lookup');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('asset_audit_events');
    }
};
