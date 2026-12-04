<?php
namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\User;
use App\Services\AssetAudit;
use App\Services\AssetHistory;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class AssetController extends Controller{
    public function index(Request $request){
        $assets = Asset::query()
            ->where('organization_id', $request->user()->organization_id)
            ->with(['category', 'assignedUser', 'brand', 'location']) // Incluimos al usuario asignado
            ->latest()
            ->get();

        return response()->json([
            'data' => $assets
        ]);
    }

    // HU-09 / Tarea #95: inventario personal del usuario autenticado.
    public function employeeAssets(Request $request){
        $user = $request->user();
        if (!$user->organization_id) {
            return response()->json([
                'message' => 'Tu cuenta no tiene una organización asignada.'
                ], 403);
        }

        $assets = Asset::query()
            ->where('organization_id', $user->organization_id)
            ->where('assigned_user_id', $user->id)
            ->with(['category', 'brand', 'location'])
            ->latest()
            ->get();

        return response()->json($assets->map(function ($asset) {
            return [
                'id' => (string) $asset->id,
                'code' => $asset->code,
                'type' => $asset->category?->name,
                'model' => $asset->model,
                'serial_number' => $asset->serial_number,
                'status' => $asset->status,
                'created_at' => $asset->created_at?->toISOString(),
                ];
                }));
        }

    public function history(Request $request, $id, AssetHistory $history)
    {
        $user = $request->user();
        abort_unless($user->organization_id, 403);
        $asset = Asset::where('organization_id', $user->organization_id)->findOrFail($id);

        return response()->json(['data' => $history->forAsset($asset, $user)]);
    }

    public function store(Request $request){
        $user = $request->user();
        abort_unless($user->organization_id, 403);

        $validated = $request->validate([
            'category_id' => [
                'required',
                Rule::exists('categories', 'id')
                ->where('organization_id', $user->organization_id),
            ],

            'assigned_user_id' => [
                'nullable',
                Rule::exists('users', 'id')
                ->where('organization_id', $user->organization_id),
            ],

            'code' => [
                'required',
                'string',
                Rule::unique('assets')->where(fn ($query) => $query->where('organization_id', $user->organization_id))
            ],


            'serial_number' => [
                'nullable',
                'string',
                Rule::unique('assets')->where(fn ($query) => $query->where('organization_id', $user->organization_id))
            ],
            

            'brand_id' => [
                'nullable',
                Rule::exists('brands', 'id')
                ->where('organization_id', $user->organization_id),
            ],

            'model' => 'required|string',
            
            'location_id' => [
                'nullable',
                Rule::exists('locations', 'id')
                ->where('organization_id', $user->organization_id),
            ],

            'status' => 'required|in:activo,mantenimiento,baja',
            'purchase_date' => 'nullable|date'
        ]);

        $validated['organization_id'] = $user->organization_id;

        $asset = DB::transaction(function () use ($validated, $user) {
            $asset = Asset::create($validated);
            AssetAudit::record($asset, $user, 'alta',
                'Registro del equipo '.$asset->code.'. Estado inicial: '.AssetAudit::statusLabel($asset->status).'.');
            if ($asset->assigned_user_id) {
                $name = User::where('organization_id', $user->organization_id)
                    ->find($asset->assigned_user_id)?->name ?? 'Usuario no disponible';
                AssetAudit::record($asset, $user, 'asignacion', 'Asignación inicial a '.$name.'.');
            }
            return $asset;
        });

        return response()->json([
            'message' => 'Equipo registrado correctamente.',
            'asset' => $asset
        ], 201);
    }

    // Método para la segunda tarea del sprint 3 (vincular equipos a un empleaso)
    public function assign(Request $request, $id){
        $user = $request->user();
        abort_unless($user->organization_id, 403);
        $validated = $request->validate(['user_id' => 'required|integer|exists:users,id']);

        return DB::transaction(function () use ($user, $validated, $id) {
            $asset = Asset::where('organization_id', $user->organization_id)->lockForUpdate()->findOrFail($id);
            if ($asset->status !== 'activo') {
                return response()->json(['message' => 'El equipo no está activo.'], 422);
            }
            $targetUser = User::where('organization_id', $user->organization_id)->find($validated['user_id']);
            if (!$targetUser) {
                return response()->json(['message' => 'El usuario no pertenece a tu organización.'], 422);
            }
            if ((int) $asset->assigned_user_id !== (int) $targetUser->id) {
                $previousId = $asset->assigned_user_id;
                $previousName = $previousId ? (User::where('organization_id', $user->organization_id)
                    ->find($previousId)?->name ?? 'Usuario no disponible') : null;
                $asset->assigned_user_id = $targetUser->id;
                $asset->save();
                AssetAudit::record($asset, $user, $previousId ? 'transferencia' : 'asignacion',
                    $previousId ? 'Transferencia de '.$previousName.' a '.$targetUser->name.'.'
                        : 'Equipo asignado a '.$targetUser->name.'.');
            }
            return response()->json([
                'message' => 'Equipo asignado correctamente.',
                'asset' => $asset->load('assignedUser'),
            ]);
        });
    }

    public function updateStatus(Request $request, $id){
        $user = $request->user();
        abort_unless($user->organization_id, 403);
        $validated = $request->validate(['status' => 'required|in:activo,mantenimiento,baja']);

        return DB::transaction(function () use ($user, $validated, $id) {
            $asset = Asset::where('organization_id', $user->organization_id)->lockForUpdate()->findOrFail($id);
            if ($user->role === 'tecnico' && (int) $asset->assigned_user_id !== (int) $user->id) {
                return response()->json([
                    'message' => 'No tienes permisos para cambiar el estado de un equipo que no tienes asignado.',
                ], 403);
            }
            $previous = $asset->status;
            $next = $validated['status'];
            if ($previous !== $next) {
                $asset->status = $next;
                $asset->save();
                AssetAudit::record($asset, $user, $next,
                    'Cambio de estado: '.AssetAudit::statusLabel($previous).' → '.AssetAudit::statusLabel($next).'.');
            }
            return response()->json(['message' => 'Estado actualizado correctamente.', 'asset' => $asset]);
        });
    }

    //Eliminar un equipo (Solo admin_ti, obvaimente)
    public function destroy($id){
        $asset = Asset::findOrFail($id);
        $asset->delete(); //Usamos SoftDeletes (no borra de la BD, solo lo oculta)
        return response()->json([
            'message' => 'Equipo eliminado correctamente.'
        ], 200);
    }
}