<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\AssetAuditEvent;
use App\Models\User;

class AssetAudit
{
    public static function record(Asset $asset, User $actor, string $type, string $description): void
    {
        AssetAuditEvent::create([
            'organization_id' => $asset->organization_id,
            'asset_id' => $asset->id,
            'actor_id' => $actor->id,
            'actor_name' => $actor->name,
            'type' => $type,
            'description' => $description,
            'occurred_at' => now(),
        ]);
    }

    public static function statusLabel(string $status): string
    {
        return match ($status) {
            'activo' => 'Activo',
            'mantenimiento' => 'En mantenimiento',
            'baja' => 'Dado de baja',
            default => $status,
        };
    }
}
