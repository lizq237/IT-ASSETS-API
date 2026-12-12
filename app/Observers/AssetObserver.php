<?php
namespace App\Observers;
use App\Models\Asset;
use App\Models\AuditLog;

class AssetObserver{
    public function created(Asset $asset){
        $this->log($asset, 'created', null, $asset->getAttributes());
    }

    public function updated(Asset $asset){
        $changes = $asset->getChanges();
        unset($changes['updated_at']); //Ignora actualización de timestamp

        if(!empty($changes)){
            $oldValues = [];
            foreach(array_keys($changes) as $key){
                $oldValues[$key] = $asset->getOriginal($key);
            }
            $this->log($asset, 'updated', $oldValues, $changes);
        }
    }

    public function deleted(Asset $asset){
        $this->log($asset, 'deleted', $asset->getAttributes(), null);
    }

    private function log(Asset $asset, string $action, ?array $old, ?array $new){
        $user = auth()->user();
        if(!$user) return;

        AuditLog::create([
            'organization_id' => $asset->organization_id,
            'user_id' => $user->id,
            'user_name' => $user->name,
            'action' => $action,
            'entity_type' => 'Asset',
            'entity_id' => $asset->id,
            'old_values' => $old,
            'new_values' => $new,
            'created_at' => now()->toISOString(),
        ]);
    }
}