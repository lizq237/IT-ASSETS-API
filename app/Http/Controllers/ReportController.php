<?php

namespace App\Http\Controllers;

use App\Models\Asset;
use App\Models\Ticket;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    public function exportPdf(Request $request)
    {
        $user = $request->user();
        abort_unless($user->organization_id && $user->role === 'admin_ti', 403);
        $validated = $request->validate(['tipo' => 'sometimes|required|in:inventario,asignados,incidencias']);
        $type = $validated['tipo'] ?? 'inventario';
        $organization = $user->organization()->firstOrFail();
        $issuedAt = now();
        $headers = [];
        $rows = [];
        $summary = [];

        if ($type === 'incidencias') {
            // Atendidas = tickets actualmente resueltos o cerrados.
            $title = 'Incidencias atendidas';
            $tickets = Ticket::where('organization_id', $organization->id)
                ->whereIn('status', ['resuelto', 'cerrado'])->orderBy('created_at', 'desc')->get();
            $assets = Asset::withTrashed()->where('organization_id', $organization->id)
                ->whereIn('id', $tickets->pluck('asset_id')->filter()->unique()->values()->all())
                ->get(['id', 'code', 'model'])->keyBy('id');
            $ids = $tickets->pluck('user_id')->merge($tickets->pluck('assigned_technician_id'))
                ->filter()->unique()->values()->all();
            $people = User::where('organization_id', $organization->id)->whereIn('id', $ids)->pluck('name', 'id');
            $summary = ['Total atendidas' => $tickets->count(),
                'Resueltas' => $tickets->where('status', 'resuelto')->count(),
                'Cerradas' => $tickets->where('status', 'cerrado')->count()];
            $headers = ['Equipo', 'Incidencia', 'Prioridad', 'Estado', 'Reportante', 'Técnico asignado', 'Fecha de reporte'];
            foreach ($tickets as $ticket) {
                $asset = $assets->get($ticket->asset_id);
                $rows[] = [$asset ? $asset->code.' / '.$asset->model : 'No disponible', $ticket->title,
                    ucfirst($ticket->priority ?? ''), ucfirst($ticket->status ?? ''),
                    $people->get($ticket->user_id, 'No registrado'),
                    $people->get($ticket->assigned_technician_id, 'Sin asignar'),
                    $ticket->created_at?->format('d/m/Y H:i') ?? 'No registrada'];
            }
        } else {
            $title = $type === 'asignados' ? 'Inventario asignado' : 'Inventario general';
            $query = Asset::where('organization_id', $organization->id)
                ->with(['category', 'brand', 'location', 'assignedUser'])->orderBy('code');
            if ($type === 'asignados') $query->whereNotNull('assigned_user_id');
            $assets = $query->get();
            $summary = ['Total de equipos' => $assets->count(),
                'Asignados' => $assets->whereNotNull('assigned_user_id')->count(),
                'Activos' => $assets->where('status', 'activo')->count(),
                'Mantenimiento' => $assets->where('status', 'mantenimiento')->count(),
                'Baja' => $assets->where('status', 'baja')->count()];
            $headers = ['Código', 'Serie', 'Marca / modelo', 'Categoría', 'Ubicación', 'Estado', 'Responsable', 'Compra'];
            foreach ($assets as $asset) {
                $rows[] = [$asset->code, $asset->serial_number ?? '—',
                    ($asset->brand?->name ?? '—').' / '.$asset->model, $asset->category?->name ?? '—',
                    $asset->location?->name ?? '—', ucfirst($asset->status),
                    $asset->assignedUser?->name ?? 'Sin asignar', $asset->purchase_date ?? '—'];
            }
        }

        return Pdf::loadView('reports.export', [
            'title' => $title, 'organization' => $organization->company_name,
            'issuedAt' => $issuedAt->format('d/m/Y H:i:s T'), 'issuedBy' => $user->name,
            'summary' => $summary, 'headers' => $headers, 'rows' => $rows,
        ])->setPaper('a4', 'landscape')->setOption('isRemoteEnabled', false)
            ->download('sysbase-'.$type.'-'.$issuedAt->format('Ymd-His').'.pdf');
    }
}
