<?php
namespace App\Models;
use MongoDB\Laravel\Eloquent\Model;

class AuditLog extends Model{
    protected $connection = 'mongodb';
    protected $fillable = [
        'organization_id',
        'user_id',
        'user_name',
        'action',
        'entity_type',
        'entity_id',
        'old_values',
        'new_values',
        'created_at',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'user_id' => 'integer',
    ];
}