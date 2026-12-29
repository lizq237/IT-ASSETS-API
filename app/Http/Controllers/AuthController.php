<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class AuthController extends Controller
{
    /**
     * Login universal. Devuelve un token Bearer y los datos mínimos del usuario.
     * Endpoint consumido por web (React) y móvil.
     */
    public function login(Request $request): JsonResponse
    {
        $credentials = $request->validate([
            'email' => ['required', 'email'],
            'password' => ['required', 'string'],
            'device_name' => ['sometimes', 'string', 'in:web,mobile'],
            'installation_id' => ['sometimes', 'uuid'],

        ]);

        $user = User::where('email', $credentials['email'])->first();

        if (! $user || ! Hash::check($credentials['password'], $user->password)) {
            return response()->json([
                'message' => 'Credenciales incorrectas.',
            ], 401);
        }

        // Cada instalación móvil conserva su sesión. Los clientes anteriores siguen funcionando.
        $deviceName = $credentials['device_name'] ?? 'web';
        if ($deviceName === 'mobile' && isset($credentials['installation_id'])) {
            $deviceName .= ':'.$credentials['installation_id'];
        }
        $token = \Illuminate\Support\Facades\DB::transaction(function () use ($user, $deviceName) {
            $user->tokens()->where('name', $deviceName)->delete();
            return $user->createToken($deviceName)->plainTextToken;
        });

        return response()->json([
            'access_token' => $token,
            'token_type' => 'Bearer',
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'organization_id' => $user->organization_id,
            ],
        ], 200);
    }

    /**
     * Cierra la sesión revocando únicamente el token actual.
     */
    public function logout(Request $request): JsonResponse
    {
        $request->user()->currentAccessToken()->delete();

        return response()->json([
            'message' => 'Sesión cerrada correctamente.',
        ], 200);
    }

    /**
     * Devuelve el usuario autenticado. Útil para hidratar el frontend
     * cuando recarga la página teniendo un token en localStorage.
     */
    public function me(Request $request): JsonResponse
    {
        $user = $request->user();

        return response()->json([
            'user' => [
                'id' => $user->id,
                'name' => $user->name,
                'email' => $user->email,
                'role' => $user->role,
                'organization_id' => $user->organization_id,
            ],
        ], 200);
    }
}