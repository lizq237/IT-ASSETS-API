<?php

namespace App\Services;

use App\Models\DeviceToken;
use Google\Auth\Credentials\ServiceAccountCredentials;
use Google\Auth\HttpHandler\HttpHandlerFactory;
use GuzzleHttp\Client;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class FcmNotificationService
{
    // Reutilizar la autorización durante el envío a varios teléfonos.
    private ?array $authorization = null;

    protected function authorize(): array
    {
        $path = base_path(config('services.fcm.credentials'));
        if (! is_readable($path)) {
            throw new RuntimeException('Falta la cuenta de servicio de Firebase.');
        }

        $key = json_decode(file_get_contents($path), true, 32, JSON_THROW_ON_ERROR);
        if (($key['type'] ?? null) !== 'service_account' || empty($key['project_id'])) {
            throw new RuntimeException('Cuenta de servicio de Firebase inválida.');
        }

        $credentials = new ServiceAccountCredentials(
            ['https://www.googleapis.com/auth/firebase.messaging'], $key
        );
        $handler = HttpHandlerFactory::build(new Client([
            'timeout' => 4, 'connect_timeout' => 2, 'allow_redirects' => false,
        ]), false);
        $result = $credentials->fetchAuthToken($handler);
        if (empty($result['access_token'])) {
            throw new RuntimeException('Firebase no autorizó el envío.');
        }

        return [$key['project_id'], $result['access_token']];
    }

    public function send(DeviceToken $device, string $title, string $body, array $data): void
    {
        if (! config('services.fcm.enabled')) {
            return;
        }

        [$projectId, $bearer] = $this->authorization ??= $this->authorize();
        $url = 'https://fcm.googleapis.com/v1/projects/'.rawurlencode($projectId).'/messages:send';
        $response = Http::acceptJson()->withToken($bearer)->connectTimeout(2)->timeout(4)
            ->withoutRedirecting()->post($url, ['message' => [
                'token' => $device->token,
                'notification' => compact('title', 'body'),
                'data' => array_map('strval', $data),
                'android' => [
                    'priority' => 'high',
                    'ttl' => '3600s',
                    'notification' => [
                        'channel_id' => 'tickets_status_channel',
                        'icon' => 'ic_ticket_status',
                        'color' => '#FE7F2D',
                        'tag' => 'ticket-'.$data['ticket_id'],
                    ],
                ],
            ]]);

        if ($response->successful()) {
            return;
        }

        $error = $response->json('error', []);
        $code = $error['status'] ?? 'UNKNOWN';
        $invalidToken = false;
        foreach ($error['details'] ?? [] as $detail) {
            if (($detail['@type'] ?? '') === 'type.googleapis.com/google.firebase.fcm.v1.FcmError') {
                $code = $detail['errorCode'] ?? $code;
            }
            foreach ($detail['fieldViolations'] ?? [] as $violation) {
                $invalidToken = $invalidToken || ($violation['field'] ?? '') === 'message.token';
            }
        }

        // Un 400 también puede indicar datos incorrectos en el mensaje.
        if ($code === 'UNREGISTERED' || ($code === 'INVALID_ARGUMENT' && ($invalidToken
            || str_contains($error['message'] ?? '', 'not a valid FCM registration token')))) {
            DeviceToken::whereKey($device->id)->where('token', $device->token)->delete();
        }
        Log::channel('single')->warning('FCM: envío rechazado.', [
            'device_id' => $device->id, 'http' => $response->status(), 'code' => $code,
        ]);
    }
}
