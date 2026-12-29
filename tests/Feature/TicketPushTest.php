<?php

namespace Tests\Feature;

use App\Models\DeviceToken;
use App\Models\Organization;
use App\Models\Ticket;
use App\Models\User;
use App\Services\FcmNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class TicketPushTest extends TestCase
{
    use RefreshDatabase;

    private User $reporter;

    protected function setUp(): void
    {
        parent::setUp();
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32)), 'services.fcm.enabled' => true]);
        Http::preventStrayRequests();
        $this->app->bind(FcmNotificationService::class, fn () => new class extends FcmNotificationService {
            protected function authorize(): array
            {
                return ['project-test', 'fake'];
            }
        });
        $this->reporter = $this->person('responsable');
    }

    private function person(string $role, ?int $org = null): User
    {
        return User::withoutEvents(fn () => User::create([
            'organization_id' => $org ?? Organization::create(['company_name' => 'Prueba'])->id,
            'email' => Str::uuid().'@example.test', 'name' => 'Prueba',
            'password' => 'test-only', 'role' => $role,
        ]));
    }

    private function sessionFor(User $user, string $installation): string
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');
        return $this->postJson('/api/login', [
            'email' => $user->email, 'password' => 'test-only', 'device_name' => 'mobile',
            'installation_id' => $installation,
        ])->assertOk()->json('access_token');
    }

    private function bearer(string $token): static
    {
        Auth::forgetGuards();
        Auth::shouldUse('web');
        return $this->withToken($token);
    }

    private function registerDevice(User $user, string $target): string
    {
        $token = $this->sessionFor($user, (string) Str::uuid());
        $this->bearer($token)->postJson('/api/employee/fcm-token', [
            'token' => $target, 'user_id' => -1, 'organization_id' => -2,
        ])->assertNoContent();
        return $token;
    }

    public function test_rotation_logout_and_two_phones(): void
    {
        $path = '/api/employee/fcm-token';
        $this->postJson($path)->assertUnauthorized();
        $a = $this->registerDevice($this->reporter, 'phone-a');
        $b = $this->registerDevice($this->reporter, 'phone-b');
        $this->bearer($a)->postJson($path, ['token' => 'rotated'])->assertNoContent();
        $this->bearer($a)->postJson($path, ['token' => 'rotated'])->assertNoContent();
        $this->assertDatabaseCount('device_tokens', 2);
        $this->assertDatabaseHas('device_tokens', ['user_id' => $this->reporter->id,
            'organization_id' => $this->reporter->organization_id, 'token' => 'rotated']);
        $this->bearer($a)->postJson('/api/logout')->assertOk();
        $this->assertDatabaseMissing('device_tokens', ['token' => 'rotated']);
        $this->bearer($b)->deleteJson($path)->assertNoContent();
        $this->assertDatabaseCount('device_tokens', 0);
        $this->bearer($a)->getJson('/api/me')->assertUnauthorized();
    }

    public function test_one_phone_changes_account_and_invalid_input_is_rejected(): void
    {
        $other = $this->person('responsable');
        $admin = $this->person('admin_ti');
        $a = $this->registerDevice($this->reporter, 'shared');
        $this->registerDevice($other, 'shared');
        $this->bearer($a)->deleteJson('/api/employee/fcm-token')->assertNoContent();
        $this->assertDatabaseHas('device_tokens', ['token' => 'shared', 'user_id' => $other->id]);
        $this->bearer($a)->postJson('/api/employee/fcm-token', ['token' => ''])->assertUnprocessable();
        $this->bearer($this->sessionFor($admin, (string) Str::uuid()))
            ->postJson('/api/employee/fcm-token', ['token' => 'admin'])->assertForbidden();
    }

    public function test_only_permanently_invalid_destinations_are_removed(): void
    {
        $this->registerDevice($this->reporter, 'test-fcm');
        $device = DeviceToken::firstOrFail();
        Http::fakeSequence()->push(['error' => ['status' => 'INVALID_ARGUMENT']], 400)
            ->pushStatus(503)->push(['error' => ['details' => [[
                '@type' => 'type.googleapis.com/google.firebase.fcm.v1.FcmError', 'errorCode' => 'UNREGISTERED',
            ]]]], 404);
        $service = app(FcmNotificationService::class);
        foreach ([1, 1, 0] as $count) {
            $service->send($device, 'Título', 'Texto', ['ticket_id' => 'example']);
            $this->assertDatabaseCount('device_tokens', $count);
        }
    }

    public function test_both_ticket_paths_notify_only_the_owner_and_protect_the_detail(): void
    {
        $uri = getenv('SYSBASE_TEST_MONGODB_URI');
        if (! $uri) {
            $this->markTestSkipped('Falta SYSBASE_TEST_MONGODB_URI para MongoDB de pruebas.');
        }
        $db = 'sysbase_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.dsn' => $uri, 'database.connections.mongodb.database' => $db]);
        $this->beforeApplicationDestroyed(fn () => (new \MongoDB\Client($uri))->dropDatabase($db));

        $admin = $this->person('admin_ti', $this->reporter->organization_id);
        $another = $this->person('responsable', $this->reporter->organization_id);
        $outside = $this->person('responsable');
        $a = $this->registerDevice($this->reporter, 'owner');
        $b = $this->registerDevice($another, 'coworker');
        $c = $this->registerDevice($outside, 'other-org');
        $staff = $admin->createToken('web')->plainTextToken;
        $ticket = Ticket::create(['user_id' => $this->reporter->id,
            'organization_id' => $this->reporter->organization_id, 'asset_id' => 19,
            'title' => 'Prueba', 'status' => 'abierto']);
        $path = '/api/tickets/'.$ticket->id;
        $detail = '/api/employee/tickets/'.$ticket->id;
        $this->bearer($a)->getJson($detail)->assertOk()->assertJsonPath('id', (string) $ticket->id);
        foreach ([$b, $c] as $other) {
            $this->bearer($other)->getJson($detail)->assertNotFound();
        }
        Http::fakeSequence()->pushStatus(200)->pushStatus(200)->pushResponse(Http::failedConnection());
        $this->bearer($a)->patchJson($path.'/status', ['status' => 'en_proceso'])->assertForbidden();
        $this->bearer($staff)->patchJson($path.'/status', ['status' => 'bad'])->assertUnprocessable();
        foreach ([1, 2] as $attempt) {
            $this->bearer($staff)->patchJson($path.'/status', ['status' => 'en_proceso'])->assertOk();
        }
        $note = ['message' => 'Listo', 'is_resolution' => true];
        $this->bearer($staff)->postJson($path.'/comments', $note)->assertOk();
        Http::assertSentCount(1);
        $this->bearer($staff)->postJson($path.'/comments', $note + ['resolve' => true])->assertOk();
        Http::assertSentCount(2);
        $this->bearer($staff)->patchJson($path.'/status', ['status' => 'cerrado'])->assertOk();
        $this->bearer($a)->getJson($detail)->assertJsonPath('status', 'cerrado');
        Http::assertSent(fn ($req) => $req['message']['token'] === 'owner'
            && $req['message']['data']['status'] === 'resuelto'
            && $req['message']['data']['asset_id'] === '19');
        Http::assertNotSent(fn ($req) => $req['message']['token'] !== 'owner');
    }
}
