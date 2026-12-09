<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use App\Models\Asset;
use App\Models\Ticket;
use App\Models\Scopes\TenantScope;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\UTCDateTime;

class DashboardController extends Controller{
    public function resumen(): JsonResponse
    {
        return response()->json([
            'data' => [
                'equipos' => [
                    'total' => \App\Models\Asset::count(),
                    'disponibles' => \App\Models\Asset::where('status', 'activo')->count(),
                    'mantenimiento' => \App\Models\Asset::where('status', 'mantenimiento')->count(),
                    'baja' => \App\Models\Asset::where('status', 'baja')->count(),
                ],
                'usuarios' => [
                    'total' => \App\Models\User::count(),
                    'responsables' => \App\Models\User::where('role', 'responsable')->count(),
                    'tecnicos' => \App\Models\User::where('role', 'tecnico')->count(),
                ],
            ],
        ]);
    }

        // #38: estadísticas de la organización del administrador.
    public function stats(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_unless(
            $user
            && $user->role === 'admin_ti'
            && $user->organization_id,
            403,
            'No tienes permiso para consultar estas estadísticas.'
        );

        return $this->buildStats(
            $request,
            (int) $user->organization_id
        );
    }

    public function superadminStats(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()?->role === 'super_admin',
            403,
            'No tienes permiso para consultar las estadísticas globales.'
        );

        return $this->buildStats($request, null);
    }

    private function buildStats(
        Request $request,
        ?int $organizationId
    ): JsonResponse {
        $validated = $request->validate([
            'range' => 'sometimes|required|in:week,month,all',
        ]);

        $range = $validated['range'] ?? 'all';

        $now = now();

        $from = match ($range) {
            'week' => $now->copy()->startOfWeek(\Carbon\Carbon::MONDAY),
            'month' => $now->copy()->startOfMonth(),
            default => null,
        };

        $assets = Asset::withoutGlobalScope(TenantScope::class);

        $ticketMatch = [];

        if ($organizationId !== null) {
            $assets->where('assets.organization_id', $organizationId);
            $ticketMatch['organization_id'] = $organizationId;
        }

        if ($from !== null) {
            $assets->whereBetween('assets.created_at', [
                $from->copy()->utc(),
                $now->copy()->utc(),
            ]);

            $ticketMatch['created_at'] = [
                '$gte' => new UTCDateTime($from),
                '$lte' => new UTCDateTime($now),
            ];
        }

        $assetGroups = (clone $assets)
            ->select('assets.status')
            ->selectRaw('COUNT(*) AS total')
            ->selectRaw(
                'COUNT(CASE WHEN assets.assigned_user_id IS NULL THEN 1 END)
                 AS sin_asignar'
            )
            ->groupBy('assets.status')
            ->get();

        $assetStates = [
            'activo' => 0,
            'mantenimiento' => 0,
            'baja' => 0,
        ];

        $assetTotal = 0;
        $available = 0;

        foreach ($assetGroups as $group) {
            $status = $group->status ?? 'sin_estado';
            $assetStates[$status] = (int) $group->total;
            $assetTotal += (int) $group->total;

            if ($status === 'activo') {
                $available = (int) $group->sin_asignar;
            }
        }

        $byCategory = $this->assetDistribution(
            $assets,
            'categories',
            'category_id',
            'Sin categoría'
        );

        $byLocation = $this->assetDistribution(
            $assets,
            'locations',
            'location_id',
            'Sin ubicación'
        );

       
        $ticketGroups = DB::connection('mongodb')
            ->table((new Ticket())->getTable())
            ->raw(function ($collection) use ($ticketMatch) {
                return $collection->aggregate([
                    ['$match' => (object) $ticketMatch],
                    [
                        '$group' => [
                            '_id' => [
                                'status' => '$status',
                                'priority' => '$priority',
                            ],
                            'total' => ['$sum' => 1],
                        ],
                    ],
                ]);
            });

        $ticketStates = [
            'abierto' => 0,
            'en_proceso' => 0,
            'resuelto' => 0,
            'cerrado' => 0,
        ];

        $ticketPriorities = [
            'baja' => 0,
            'media' => 0,
            'alta' => 0,
        ];

        $ticketTotal = 0;

        foreach ($ticketGroups as $group) {
            $status = $group['_id']['status'] ?? 'sin_estado';
            $priority = $group['_id']['priority'] ?? 'sin_prioridad';
            $count = (int) $group['total'];

            $ticketTotal += $count;

            $ticketStates[$status] =
                ($ticketStates[$status] ?? 0) + $count;

            $ticketPriorities[$priority] =
                ($ticketPriorities[$priority] ?? 0) + $count;
        }

        return response()->json([
            'data' => [
                'range' => $range,
                'organization_id' => $organizationId,
                'periodo' => [
                    'campo' => 'created_at',
                    'desde' => $from?->toISOString(),
                    'hasta' => $from ? $now->toISOString() : null,
                    'zona_horaria' => config('app.timezone'),
                ],
                'generated_at' => $now->toISOString(),
                'equipos' => [
                    'total' => $assetTotal,
                    'disponibles' => $available,
                    'por_estado' => $assetStates,
                    'por_categoria' => $byCategory,
                    'por_ubicacion' => $byLocation,
                ],
                'tickets' => [
                    'total' => $ticketTotal,
                    'por_estado' => $ticketStates,
                    'por_prioridad' => $ticketPriorities,
                ],
            ],
        ]);
    }

    private function assetDistribution(
        $assets,
        string $table,
        string $foreignKey,
        string $emptyLabel
    ): array {
        return (clone $assets)
            ->leftJoin($table . ' as catalog', function ($join) use ($foreignKey) {
                $join->on('catalog.id', '=', 'assets.' . $foreignKey)
                    ->on(
                        'catalog.organization_id',
                        '=',
                        'assets.organization_id'
                    );
            })
            ->select('catalog.id', 'catalog.name')
            ->selectRaw('COUNT(*) AS total')
            ->groupBy('catalog.id', 'catalog.name')
            ->orderByDesc('total')
            ->get()
            ->map(fn ($row) => [
                'id' => $row->id,
                'nombre' => $row->name ?? $emptyLabel,
                'total' => (int) $row->total,
            ])
            ->all();
    }

}