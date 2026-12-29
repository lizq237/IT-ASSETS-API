<?php
namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\User;
use App\Services\AssetAudit;
use App\Services\AssetHistory;
use App\Services\CatalogCache;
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
    public function employeeAssets(Request $request, CatalogCache $cache){
        $user = $request->user();
        if (!$user->organization_id) {
            return response()->json([
                'message' => 'Tu cuenta no tiene una organización asignada.'
                ], 403);
        }

        $assets = Asset::query()
            ->where('organization_id', $user->organization_id)
            ->where('assigned_user_id', $user->id)
            ->latest()
            ->get();

        // La asignación es personal y se vuelve a verificar en cada petición.
        if ($assets->isEmpty()) {
            return response()->json([])->header('X-Catalog-Cache', 'SKIP');
        }
        [$categories, $status] = $cache->categories($user->organization_id);
        $names = array_column($categories, 'name', 'id');

        return response()->json($assets->map(function ($asset) use ($names) {
            return [
                'id' => (string) $asset->id,
                'code' => $asset->code,
                'type' => $names[$asset->category_id] ?? null,
                'model' => $asset->model,
                'serial_number' => $asset->serial_number,
                'status' => $asset->status,
                'created_at' => $asset->created_at?->toISOString(),
            ];
        }))->header('X-Catalog-Cache', $status);
    }

    public function history(Request $request, $id, AssetHistory $history)
    {
        $user = $request->user();
        abort_unless($user->organization_id, 403);
        $asset = Asset::where('organization_id', $user->organization_id)->findOrFail($id);

        return response()->json(['data' => $history->forAsset($asset, $user)]);
    }

    public function show(Request $request, $id)
    {
        $user = $request->user();
        abort_unless($user->organization_id, 403);
        abort_unless(filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]), 404);

        $query = Asset::where('organization_id', $user->organization_id);
        if ($user->role !== 'admin_ti') {
            $query->where('assigned_user_id', $user->id);
        }

        return response()->json(['data' => $query->findOrFail($id)]);
    }

    // Alta y edición comparten las reglas de la ficha del equipo.
    private function assetRules(int $org, ?Asset $asset = null): array
    {
        $code = Rule::unique('assets', 'code')->where('organization_id', $org);
        $serial = Rule::unique('assets', 'serial_number')->where('organization_id', $org);
        if ($asset) {
            $code->ignore($asset);
            $serial->ignore($asset);
        }

        return [
            'category_id' => ['bail', 'required', 'integer', 'min:1',
                Rule::exists('categories', 'id')->where('organization_id', $org)],
            'code' => ['bail', 'required', 'string', 'max:255', $code],
            'serial_number' => ['bail', 'nullable', 'string', 'max:255', $serial],
            'brand_id' => ['bail', 'nullable', 'integer', 'min:1',
                Rule::exists('brands', 'id')->where('organization_id', $org)],
            'model' => ['required', 'string', 'max:255'],
            'location_id' => ['bail', 'nullable', 'integer', 'min:1',
                Rule::exists('locations', 'id')->where('organization_id', $org)],
            'purchase_date' => ['nullable', $asset ? 'date_format:Y-m-d' : 'date'],
        ];
    }

    public function update(Request $request, $id)
    {
        $user = $request->user();
        abort_unless($user->role === 'admin_ti' && $user->organization_id, 403);
        abort_unless(filter_var($id, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]), 404);

        return DB::transaction(function () use ($request, $user, $id) {
            $org = $user->organization_id;
            $asset = Asset::where('organization_id', $org)->lockForUpdate()->findOrFail($id);

            // La asignación y el estado tienen acciones e historial propios.
            $attributes = $request->validate($this->assetRules($org, $asset) + [
                'organization_id' => 'missing',
                'assigned_user_id' => 'missing',
                'status' => 'missing',
            ], [
                'code.unique' => 'Otro equipo de tu organización ya tiene este código.',
                'serial_number.unique' => 'Otro equipo ya tiene este número de serie.',
                'category_id.required' => 'Selecciona una categoría.',
                'category_id.exists' => 'Selecciona una categoría de tu organización.',
                'brand_id.exists' => 'Selecciona una marca de tu organización.',
                'location_id.exists' => 'Selecciona una ubicación de tu organización.',
            ]);

            $asset->fill($attributes);
            if ($asset->isClean()) {
                return response()->json(['message' => 'El equipo ya tenía esos datos.', 'asset' => $asset]);
            }

            $labels = [
                'code' => 'Código', 'serial_number' => 'Serie', 'model' => 'Modelo',
                'category_id' => 'Categoría', 'brand_id' => 'Marca',
                'location_id' => 'Ubicación', 'purchase_date' => 'Fecha de compra',
            ];
            $tables = ['category_id' => 'categories', 'brand_id' => 'brands', 'location_id' => 'locations'];
            $changes = [];
            foreach ($asset->getDirty() as $field => $after) {
                $before = $asset->getOriginal($field);
                if (isset($tables[$field])) {
                    $names = DB::table($tables[$field])->where('organization_id', $org)
                        ->whereIn('id', array_filter([$before, $after]))->pluck('name', 'id');
                    $before = $names->get($before);
                    $after = $names->get($after);
                }
                $changes[] = $labels[$field].' de '.($before ?? '—').' a '.($after ?? '—');
            }

            $asset->save();
            AssetAudit::record($asset, $user, 'edicion', implode(".\n", $changes).'.');

            return response()->json(['message' => 'Equipo actualizado correctamente.', 'asset' => $asset]);
        });
    }

    public function store(Request $request){
        $user = $request->user();
        abort_unless($user->organization_id, 403);

        $validated = $request->validate($this->assetRules($user->organization_id) + [
            'assigned_user_id' => ['bail', 'nullable', 'integer', 'min:1',
                Rule::exists('users', 'id')->where('organization_id', $user->organization_id)],
            'status' => 'required|in:activo,mantenimiento,baja',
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