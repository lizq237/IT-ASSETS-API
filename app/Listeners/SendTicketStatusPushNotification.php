<?php

namespace App\Listeners;

use App\Events\TicketStatusUpdated;
use App\Models\Asset;
use App\Models\DeviceToken;
use App\Services\FcmNotificationService;
use Illuminate\Support\Facades\Log;
use Throwable;

class SendTicketStatusPushNotification
{
    public function __construct(private FcmNotificationService $fcm) {}

    public function handle(TicketStatusUpdated $event): void
    {
        $ticket = $event->ticket;
        $status = $event->newStatus;
        $labels = ['en_proceso' => 'en proceso', 'resuelto' => 'resuelto', 'cerrado' => 'cerrado'];
        if (! config('services.fcm.enabled') || ! isset($labels[$status])
            || $event->previousStatus === $status || ! $ticket->organization_id || ! $ticket->user_id) {
            return;
        }

        try {
            $devices = DeviceToken::where('organization_id', $ticket->organization_id)
                ->where('user_id', $ticket->user_id)->where('platform', 'android')
                ->whereHas('user', fn ($q) => $q->where('organization_id', $ticket->organization_id)
                    ->where('role', 'responsable'))
                ->whereExists(function ($q) {
                    $q->selectRaw('1')->from('personal_access_tokens')
                        ->whereColumn('personal_access_tokens.id', 'device_tokens.personal_access_token_id')
                        ->where(fn ($q) => $q->whereNull('expires_at')->orWhere('expires_at', '>', now()));
                })->get();
            if ($devices->isEmpty()) {
                return;
            }

            $code = Asset::withTrashed()->where('organization_id', $ticket->organization_id)
                ->whereKey($ticket->asset_id)->value('code');
            $subject = $code ? "Tu reporte del equipo {$code}" : 'Tu reporte';
            foreach ($devices as $device) {
                try {
                    $this->fcm->send($device, 'SysBase · Reporte '.$labels[$status],
                        "$subject está {$labels[$status]}.", [
                            'ticket_id' => (string) $ticket->id,
                            'asset_id' => (string) $ticket->asset_id,
                            'status' => $status,
                            'event_type' => 'ticket_status_updated',
                        ]);
                } catch (Throwable $e) {
                    Log::channel('single')->warning('FCM: error al enviar el aviso.', [
                        'device_id' => $device->id, 'error' => $e::class,
                    ]);
                }
            }
        } catch (Throwable $e) {
            Log::channel('single')->warning('FCM: no se pudieron consultar los destinos.', [
                'ticket_id' => (string) $ticket->id, 'error' => $e::class,
            ]);
        }
    }
}
