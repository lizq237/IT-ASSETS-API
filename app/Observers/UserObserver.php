<?php
namespace App\Observers;
use App\Models\User;
use App\Models\AuditLog;

class UserObserver{
    public function created(User $user){
        $this->log($user, 'created', null, $user->only(['name', 'email', 'role']));
    }

    public function updated(User $user){
        $changes = $user->getChanges();
        unset($changes['updated_at']);//Ignor actualización de timestamp

        if(!empty($changes)){
            $oldValues = [];
            foreach(array_keys($changes) as $key){
                $oldValues[$key] = $user->getOriginal($key);
            }
            $this->log($user, 'updated', $oldValues, $changes);
        }
    }

    public function deleted(User $user){
        $this->log($user, 'deleted', $user->only(['name', 'email', 'role']), null);
    }

    private function log(User $user, string $action, ?array $old, ?array $new){
        $authUser = auth()->user();
        if(!$authUser || !$user->organization_id) return;

        AuditLog::create([
            'organization_id' => $user->organization_id,
            'user_id' => $authUser->id,
            'user_name' => $authUser->name,
            'action' => $action,
            'entity_type' => 'User',
            'entity_id' => $user->id,
            'old_values' => $old,
            'new_values' => $new,
            'created_at' => now()->toISOString(),
        ]);
    }
}