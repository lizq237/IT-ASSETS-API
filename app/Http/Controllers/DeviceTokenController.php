<?php

namespace App\Http\Controllers;

use App\Models\DeviceToken;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

class DeviceTokenController extends Controller
{
    private function sessionId(Request $request): int
    {
        $user = $request->user();
        $session = $user->currentAccessToken();

        abort_unless($user->organization_id && $user->role === 'responsable'
            && $session instanceof PersonalAccessToken
            && ($session->name === 'mobile' || str_starts_with($session->name, 'mobile:')), 403);

        return $session->getKey();
    }

    public function store(Request $request)
    {
        $sessionId = $this->sessionId($request);
        $user = $request->user();
        $fields = $request->validate([
            'token' => ['required', 'string', 'max:2048', 'regex:/^[!-~]+$/D'],
            'platform' => 'sometimes|required|in:android',
        ]);

        DB::transaction(function () use ($sessionId, $user, $fields) {
            abort_unless($user->tokens()->whereKey($sessionId)->lockForUpdate()->first(), 401);
            // Si el teléfono cambió de cuenta, no dejar el destino en la cuenta anterior.
            DeviceToken::where('token', $fields['token'])
                ->where('personal_access_token_id', '!=', $sessionId)->delete();

            DeviceToken::updateOrCreate(['personal_access_token_id' => $sessionId], [
                'user_id' => $user->id,
                'organization_id' => $user->organization_id,
                'platform' => 'android',
                'token' => $fields['token'],
                'last_used_at' => now(),
            ]);
        }, 3);

        return response()->noContent();
    }

    public function destroy(Request $request)
    {
        DeviceToken::where('personal_access_token_id', $this->sessionId($request))
            ->where('organization_id', $request->user()->organization_id)
            ->where('user_id', $request->user()->id)->delete();

        return response()->noContent();
    }
}
