<?php

namespace App\Services;

use App\Models\Asset;
use App\Models\AssetAuditEvent;
use App\Models\Ticket;
use App\Models\User;
use Illuminate\Support\Carbon;
use MongoDB\BSON\UTCDateTimeInterface;

class AssetHistory
{
    public function forAsset(Asset $asset, User $user): array
    {
        $events = AssetAuditEvent::where('organization_id', $user->organization_id)
            ->where('asset_id', $asset->id)->orderByDesc('id')->get()
            ->map(fn ($row) => $this->event('audit-'.$row->id, $row->occurred_at, $row->type,
                $row->description, $row->actor_name))->all();

        // Para activos anteriores a la bitácora, solo recuperar la fecha real de alta si existe.
        if ($asset->created_at && !collect($events)->contains('type', 'alta')) {
            $events[] = $this->event('legacy-'.$asset->id, $asset->created_at, 'alta',
                'Alta anterior a la bitácora. No se registró el ejecutor.', null);
        }

        $tickets = $this->ticketsFor($asset, $user);
        $people = User::where('organization_id', $user->organization_id)
            ->whereIn('id', $tickets->pluck('user_id')->filter()->unique()->values()->all())
            ->pluck('name', 'id');

        foreach ($tickets as $ticket) {
            $id = (string) $ticket->id;
            if ($ticket->created_at) {
                $events[] = $this->event('ticket-'.$id.'-open', $ticket->created_at, 'ticket_abierto',
                    'Incidencia registrada: '.$ticket->title, $people->get($ticket->user_id));
            }
            $resolvedHistory = false;
            foreach (($ticket->status_history ?? []) as $index => $change) {
                $to = data_get($change, 'to_status');
                $date = data_get($change, 'created_at');
                if ($to === 'resuelto') $resolvedHistory = true;
                if (!$date || !in_array($to, ['abierto', 'en_proceso', 'resuelto', 'cerrado'], true)) continue;
                $from = data_get($change, 'from_status');
                $events[] = $this->event('ticket-'.$id.'-status-'.$index, $date, 'ticket_'.$to,
                    $ticket->title.': '.($from ? $this->ticketLabel($from).' → ' : '').$this->ticketLabel($to).'.',
                    data_get($change, 'user_name'));
            }
            // Compatibilidad con tickets resueltos antes de status_history. No deducir fechas de updated_at.
            if (!$resolvedHistory && $ticket->resolved_at && in_array($ticket->status, ['resuelto', 'cerrado'], true)) {
                $actor = null;
                foreach (($ticket->comments ?? []) as $comment) {
                    if (data_get($comment, 'is_resolution') && data_get($comment, 'created_at') &&
                        $this->date(data_get($comment, 'created_at')) === $this->date($ticket->resolved_at)) {
                        $actor = data_get($comment, 'user_name');
                    }
                }
                $events[] = $this->event('ticket-'.$id.'-legacy-resolved', $ticket->resolved_at, 'ticket_resuelto',
                    'Incidencia resuelta: '.$ticket->title, $actor);
            }
        }

        // ISO UTC normalizado: orden cronológico descendente, incluso con distintos husos.
        return collect($events)->filter(fn ($event) => $event['date'] !== null)
            ->sortByDesc('date')->values()->all();
    }

    public function ticketsFor(Asset $asset, User $user)
    {
        $query = Ticket::where('organization_id', $user->organization_id)->where('asset_id', $asset->id);
        // Conserva la visibilidad de tickets del TicketController actual.
        if ($user->role === 'tecnico') {
            $query->where(function ($query) use ($user) {
                $query->where('assigned_technician_id', $user->id)->orWhere(function ($query) {
                    $query->whereNull('assigned_technician_id')->where('status', 'abierto');
                });
            });
        } elseif ($user->role !== 'admin_ti') {
            $query->where('user_id', $user->id);
        }
        return $query->get();
    }

    private function event(string $id, $date, string $type, string $description, ?string $actor): array
    {
        return ['id' => $id, 'date' => $this->date($date), 'type' => $type,
            'description' => $description, 'responsible' => $actor ?? 'No registrado'];
    }

    private function date($value): ?string
    {
        if ($value === null || $value === '') return null;
        try {
            if ($value instanceof UTCDateTimeInterface) $value = $value->toDateTime();
            return Carbon::parse($value)->utc()->toISOString();
        } catch (\Exception) {
            return null;
        }
    }

    private function ticketLabel(string $status): string
    {
        return match ($status) {
            'abierto' => 'Abierto', 'en_proceso' => 'En proceso',
            'resuelto' => 'Resuelto', 'cerrado' => 'Cerrado', default => $status,
        };
    }
}
