<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\Ticket;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

use Carbon\CarbonImmutable;
use MongoDB\BSON\UTCDateTime;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ReportController extends Controller
{
        // #32: Exportación de inventario y tickets a CSV
    public function exportCsv(Request $request): StreamedResponse
    {
        $user = $request->user();

        abort_unless(
            $user->role === 'admin_ti' && $user->organization_id,
            403
        );

        $org = (int) $user->organization_id;

        $tickets = in_array(
            $request->input('tipo'),
            ['tickets', 'incidencias'],
            true
        );

        // Validación de filtros
        $filters = $request->validate([
            'tipo' => 'sometimes|required|string|in:inventario,tickets,incidencias',
            'organization_id' => 'sometimes|required|integer|min:1',
            'status' => $tickets
                ? 'nullable|string|in:abierto,en_proceso,resuelto,cerrado'
                : 'nullable|string|in:activo,mantenimiento,baja',
            'category_id' => 'nullable|integer|min:1',
            'location_id' => 'nullable|integer|min:1',
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => $request->filled('desde')
                ? 'nullable|date_format:Y-m-d|after_or_equal:desde'
                : 'nullable|date_format:Y-m-d',
        ]);

        // Evitar consultar información de otra organización
        abort_if(
            isset($filters['organization_id'])
            && (int) $filters['organization_id'] !== $org,
            403
        );

        // PostgreSQL para equipos y MongoDB para tickets
        $query = $tickets ? Ticket::query() : Asset::query();

        $query->where('organization_id', $org);

        // Filtro por estado
        if (isset($filters['status'])) {
            $query->where('status', $filters['status']);
        }

        // Filtro por fecha inicial
        if (isset($filters['desde'])) {
            $start = CarbonImmutable::parse($filters['desde'])
                ->startOfDay()->utc();

            $query->where(
                'created_at',
                '>=',
                $tickets ? new UTCDateTime($start) : $start
            );
        }

        // Filtro por fecha final, incluyendo el día completo
        if (isset($filters['hasta'])) {
            $end = CarbonImmutable::parse($filters['hasta'])
                ->startOfDay()->addDay()->utc();

            $query->where(
                'created_at',
                '<',
                $tickets ? new UTCDateTime($end) : $end
            );
        }

        $type = $tickets ? 'tickets' : 'inventario';

        $filename = 'sysbase-'.$type.'-'
            .now()->format('Ymd-His').'.csv';

        // Generación y descarga del archivo CSV
        return response()->streamDownload(
            function () use ($query, $filters, $org, $tickets) {

                $out = fopen('php://output', 'wb');

                try {
                    // UTF-8 BOM para mostrar acentos correctamente en Excel
                    fwrite($out, "\xEF\xBB\xBF");

                    if ($tickets) {
                        $this->writeTicketCsv(
                            $out, $query, $filters, $org
                        );
                    } else {
                        $this->writeInventoryCsv(
                            $out, $query, $filters, $org
                        );
                    }
                } finally {
                    fclose($out);
                }

            },
            $filename,
            [
                'Content-Type' => 'text/csv; charset=UTF-8',
                'Cache-Control' => 'private, no-store',
            ]
        );
    }

    // Filtros de categoría y ubicación
    private function filterCsvAssets(
        $query,
        array $filters,
        int $org
    ): void {
        foreach (['category_id', 'location_id'] as $field) {
            if (isset($filters[$field])) {
                $query->where($field, (int) $filters[$field]);
            }
        }

        $sameOrg = fn ($relation) =>
            $relation->where('organization_id', $org);

        $query->with([
            'category' => $sameOrg,
            'location' => $sameOrg,
        ]);
    }

    // Exportación del inventario de activos
    private function writeInventoryCsv(
        $out,
        $query,
        array $filters,
        int $org
    ): void {
        $this->csvRow($out, [
            'Código',
            'Serie',
            'Marca',
            'Modelo',
            'Categoría',
            'Ubicación',
            'Estado',
            'Responsable',
            'Fecha de compra',
            'Fecha de registro',
        ]);

        $this->filterCsvAssets($query, $filters, $org);

        $sameOrg = fn ($relation) =>
            $relation->where('organization_id', $org);

        $query->with([
            'brand' => $sameOrg,
            'assignedUser' => $sameOrg,
        ]);

        // Consultar los equipos por lotes
        foreach ($query->lazyById(250) as $asset) {
            $this->csvRow($out, [
                $asset->code,
                $asset->serial_number,
                $asset->brand?->name,
                $asset->model,
                $asset->category?->name,
                $asset->location?->name,
                $asset->status,
                $asset->assignedUser?->name ?? 'Sin asignar',
                $asset->purchase_date,
                $asset->created_at?->format('Y-m-d H:i:s'),
            ]);
        }
    }

    // Exportación de tickets de soporte
    private function writeTicketCsv(
        $out,
        $query,
        array $filters,
        int $org
    ): void {
        $this->csvRow($out, [
            'Folio',
            'Código del equipo',
            'Categoría',
            'Ubicación',
            'Título',
            'Descripción',
            'Estado',
            'Prioridad',
            'Reportante',
            'Técnico',
            'Fecha de registro',
        ]);

        $filterByAsset = isset($filters['category_id'])
            || isset($filters['location_id']);

        $query->select([
            '_id',
            'asset_id',
            'title',
            'description',
            'status',
            'priority',
            'user_id',
            'assigned_technician_id',
            'created_at',
        ])->orderBy('_id')->chunk(
            250,
            function ($batch) use (
                $out,
                $filters,
                $org,
                $filterByAsset
            ) {
                // Consultar los equipos relacionados desde PostgreSQL
                $assets = Asset::withTrashed()
                    ->where('organization_id', $org)
                    ->whereIn(
                        'id',
                        $batch->pluck('asset_id')
                            ->filter()->unique()->values()->all()
                    );

                $this->filterCsvAssets($assets, $filters, $org);

                $byId = $assets->get()->keyBy('id');

                // Obtener los nombres de reportantes y técnicos
                $ids = $batch->pluck('user_id')
                    ->merge($batch->pluck('assigned_technician_id'))
                    ->filter()->unique()->values()->all();

                $names = User::where('organization_id', $org)
                    ->whereIn('id', $ids)
                    ->pluck('name', 'id');

                foreach ($batch as $ticket) {
                    $asset = $byId->get($ticket->asset_id);

                    if ($filterByAsset && ! $asset) {
                        continue;
                    }

                    $this->csvRow($out, [
                        (string) $ticket->id,
                        $asset?->code ?? 'No disponible',
                        $asset?->category?->name,
                        $asset?->location?->name,
                        $ticket->title,
                        $ticket->description,
                        $ticket->status,
                        $ticket->priority,
                        $names->get(
                            $ticket->user_id,
                            'No registrado'
                        ),
                        $names->get(
                            $ticket->assigned_technician_id,
                            'Sin asignar'
                        ),
                        $ticket->created_at?->format('Y-m-d H:i:s'),
                    ]);
                }
            }
        );
    }

    // Escribir cada fila y evitar fórmulas no deseadas en Excel
    private function csvRow($out, array $values): void
    {
        $cells = array_map(static function ($value) {
            $text = (string) ($value ?? '');

            return preg_match(
                '/^(?:[\t\r\n]|[\p{Z}\p{C}]*[=+@-])/u',
                $text
            ) ? "'".$text : $text;

        }, $values);

        fputcsv($out, $cells, ',', '"', '', "\r\n");
    }
    
    public function exportPdf(Request $request)
    {
        $user = $request->user();
        abort_unless($user->organization_id && $user->role === 'admin_ti', 403);
        $validated = $request->validate(['tipo' => 'sometimes|required|in:inventario,asignados,incidencias,mantenimiento',
            'status' => 'nullable|string|in:activo,mantenimiento,baja,abierto,en_proceso,resuelto,cerrado',
            'category_id' => 'nullable|integer|min:1',
            'location_id' => 'nullable|integer|min:1',
            'desde' => 'nullable|date_format:Y-m-d',
            'hasta' => $request->filled('desde')
            ? 'nullable|date_format:Y-m-d|after_or_equal:desde'
            : 'nullable|date_format:Y-m-d',
        ]);
        $type = $validated['tipo'] ?? 'inventario';
        $organization = $user->organization()->firstOrFail();
        $issuedAt = now();
        $headers = [];
        $rows = [];
        $summary = [];

        if ($type === 'incidencias') {
            // Atendidas = tickets actualmente resueltos o cerrados.
            $title = 'Incidencias atendidas';
            $query = Ticket::where('organization_id', $organization->id)->orderBy('created_at', 'desc');

            if(!empty($validated['status'])){
                $query->where('status', $validated['status']);
            }

            if(!empty($validated['desde'])){
                $start = CarbonImmutable::parse($validated['desde'])->startOfDay()->utc();
                $query->where('created_at', '>=', new UTCDateTime($start));
            }

            if(!empty($validated['hasta'])){
                $end = CarbonImmutable::parse($validated['hasta'])->startOfDay()->addDay()->utc();
                $query->where('created_at', '<', new UTCDateTime($end));
            }

            $tickets = $query->get();

            $assetsQuery = Asset::withTrashed()->where('organization_id', $organization->id)->whereIn('id', $tickets->pluck('asset_id')->filter()->unique()->values()->all());

            if(!empty($validated['category_id'])){
                $assetsQuery->where('category_id', $validated['category_id']);
            }

            if(!empty($validated['location_id'])){
                $assetsQuery->where('location_id', $validated['location_id']);
            }

            $assets = $assetsQuery->get(['id', 'code', 'model'])->keyBy('id');

            $ids = $tickets->pluck('user_id')->merge($tickets->pluck('assigned_technician_id'))->filter()->unique()->values()->all();
            $people = User::where('organization_id', $organization->id)->whereIn('id', $ids)->pluck('name', 'id');

            $summary = ['Total' => $tickets->count(), 'Abiertas' => $tickets->where('status', 'abierto')->count(), 'En proceso' => $tickets->where('status', 'en_proceso')->count(), 'Resueltas' => $tickets->where('status', 'resuelto')->count(), 'Cerradas' => $tickets->where('status', 'cerrado')->count(),];
            $headers = ['Equipo', 'Incidencia', 'Prioridad', 'Estado', 'Reportante', 'Técnico asignado', 'Fecha de reporte'];

            foreach ($tickets as $ticket){
                $asset = $assets->get($ticket->asset_id);

                if((!empty($validated['category_id']) || !empty($validated['location_id'])) && !$asset){
                    continue;
                }

                $rows[] = [
                    $asset ? $asset->code.' / '.$asset->model : 'No disponible',
                    $ticket->title,
                    ucfirst($ticket->priority ?? ''),
                    ucfirst($ticket->status ?? ''),
                    $people->get($ticket->user_id, 'No registrado'),
                    $people->get($ticket->assigned_technician_id, 'Sin asignar'),
                    $ticket->created_at?->format('d/m/Y H:i') ?? 'No registrada',
                ];
            }
        }else{
            $title = match ($type){
                'asignados' => 'Inventario asignado',
                'mantenimiento' => 'Equipos en mantenimiento',
                default => 'Inventario general',
            };

            $query = Asset::where('organization_id', $organization->id)->with(['category', 'brand', 'location', 'assignedUser'])->orderBy('code');

            if($type === 'asignados'){
                $query->whereNotNull('assigned_user_id');
            }elseif($type === 'mantenimiento'){
                $query->where('status', 'mantenimiento');
            }elseif(!empty($validated['status'])){
                $query->where('status', $validated['status']);
            }

            if(!empty($validated['category_id'])){
                $query->where('category_id', $validated['category_id']);
            }

            if(!empty($validated['location_id'])){
                $query->where('location_id', $validated['location_id']);
            }

            if(!empty($validated['desde'])){
                $start = CarbonImmutable::parse($validated['desde'])->startOfDay()->utc();
                $query->where('created_at', '>=', $start);
            }

            if(!empty($validated['hasta'])){
                $end = CarbonImmutable::parse($validated['hasta'])->startOfDay()->addDay()->utc();
                $query->where('created_at', '<', $end);
            }

            $assets = $query->get();

            $summary = [
                'Total de equipos' => $assets->count(),
                'Asignados' => $assets->whereNotNull('assigned_user_id')->count(),
                'Activos' => $assets->where('status', 'activo')->count(),
                'Mantenimiento' => $assets->where('status', 'mantenimiento')->count(),
                'Baja' => $assets->where('status', 'baja')->count(),
            ];

            $headers = ['Código', 'Serie', 'Marca / modelo', 'Categoría', 'Ubicación', 'Estado', 'Responsable', 'Compra',];

            foreach($assets as $asset){
                $rows[] = [
                    $asset->code,
                    $asset->serial_number ?? '—',
                    ($asset->brand?->name ?? '—').' / '.$asset->model,
                    $asset->category?->name ?? '—',
                    $asset->location?->name ?? '—',
                    ucfirst($asset->status),
                    $asset->assignedUser?->name ?? 'Sin asignar',
                    $asset->purchase_date ?? '—',
                ];
            }
        }

        return Pdf::loadView('reports.export', [
            'title' => $title,
            'organization' => $organization->company_name,
            'issuedAt' => $issuedAt->format('d/m/Y H:i:s T'),
            'issuedBy' => $user->name,
            'summary' => $summary,
            'headers' => $headers,
            'rows' => $rows,
        ])->setPaper('a4', 'landscape')
            ->setOption('isRemoteEnabled', false)
            ->download('sysbase-'.$type.'-'.$issuedAt->format('Ymd-His').'.pdf');
    }
}
