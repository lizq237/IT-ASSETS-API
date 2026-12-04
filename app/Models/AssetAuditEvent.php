<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class AssetAuditEvent extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'organization_id', 'asset_id', 'actor_id', 'actor_name',
        'type', 'description', 'occurred_at',
    ];

    protected $casts = ['occurred_at' => 'datetime'];
}
