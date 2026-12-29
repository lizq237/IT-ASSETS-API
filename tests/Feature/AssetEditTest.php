<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\AssetAuditEvent;
use App\Models\AuditLog;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Location;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use Laravel\Sanctum\Sanctum;
use MongoDB\Client;
use Tests\TestCase;

class AssetEditTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $staff;

    private User $employee;

    private Asset $asset;

    private int $foreign;

    private array $fields;

    protected function beforeRefreshingDatabase(): void
    {
        $database = app('db')->connection()->getDatabaseName();
        if ($database !== ':memory:' && ! str_ends_with($database, '_test')) {
            $this->markTestSkipped('Usa SQLite en memoria o una base de pruebas que termine en _test.');
        }
    }

    protected function setUp(): void
    {
        parent::setUp();
        config(['catalogs.enabled' => false]);
        // La auditoría de MongoDB usa exclusivamente una base temporal de pruebas.
        $uri = getenv('SYSBASE_TEST_MONGODB_URI');
        if ($uri) {
            $testDb = 'edit_test_'.bin2hex(random_bytes(8));
            config(['database.connections.mongodb.dsn' => $uri, 'database.connections.mongodb.database' => $testDb]);
            $this->beforeApplicationDestroyed(fn () => (new Client($uri))->dropDatabase($testDb));
        } else {
            Event::fake(['eloquent.updated: '.Asset::class, 'eloquent.deleted: '.Asset::class]);
        }

        $org = Organization::create(['company_name' => 'Universidad'])->id;
        $this->foreign = Organization::create(['company_name' => 'Otra escuela'])->id;
        $this->admin = $this->person('admin_ti', $org);
        $this->staff = $this->person('tecnico', $org);
        $this->employee = $this->person('responsable', $org);
        $this->fields = [
            'code' => 'PC-11', 'serial_number' => 'SN-11', 'model' => 'PC inicial',
            'category_id' => Category::create(['name' => 'PC', 'organization_id' => $org])->id,
            'location_id' => Location::create(['name' => 'Aula A', 'organization_id' => $org])->id,
            'brand_id' => Brand::create(['name' => 'Marca', 'organization_id' => $org])->id,
            'purchase_date' => '2026-05-01',
        ];
        $this->asset = Asset::create($this->fields + [
            'organization_id' => $org, 'assigned_user_id' => $this->employee->id, 'status' => 'mantenimiento',
        ]);
    }

    private function person(string $role, int $org): User
    {
        return User::create(['name' => $role, 'role' => $role, 'organization_id' => $org,
            'email' => "$role-$org@example.test", 'password' => 'test-only']);
    }

    public function test_admin_edits_record_without_changing_assignment_or_status(): void
    {
        $id = $this->asset->id;
        $newRoom = Location::create(['name' => 'Aula B', 'organization_id' => $this->admin->organization_id]);
        Sanctum::actingAs($this->admin);
        $this->getJson("/api/assets/$id")->assertOk()->assertJsonPath('data.code', 'PC-11');
        $fields = ['model' => 'Modelo nuevo', 'location_id' => $newRoom->id,
            'brand_id' => null, 'purchase_date' => null] + $this->fields;
        $this->putJson("/api/assets/$id", $fields)->assertOk()
            ->assertJsonPath('asset.assigned_user_id', $this->employee->id)
            ->assertJsonPath('asset.status', 'mantenimiento');
        $this->assertDatabaseHas('assets', ['id' => $id] + $fields);
        $this->putJson("/api/assets/$id", $fields)->assertOk();
        $events = AssetAuditEvent::where('asset_id', $id)->where('type', 'edicion')->get();
        $this->assertCount(1, $events);
        $this->assertStringContainsString('Aula A a Aula B', $events->first()->description);
        if (getenv('SYSBASE_TEST_MONGODB_URI')) {
            $log = AuditLog::where('entity_type', 'Asset')->where('action', 'updated')->firstOrFail();
            $this->assertSame('PC inicial', $log->old_values['model']);
            $this->assertSame('Modelo nuevo', $log->new_values['model']);
        }
    }

    public function test_permissions_and_organization_boundaries(): void
    {
        $other = $this->person('admin_ti', $this->foreign);
        $path = '/api/assets/'.$this->asset->id;
        $this->getJson($path)->assertUnauthorized();
        Sanctum::actingAs($other);
        $this->getJson($path)->assertNotFound();
        $this->putJson($path, $this->fields)->assertNotFound();
        Sanctum::actingAs($this->employee);
        $this->getJson($path)->assertOk();
        $this->putJson($path, $this->fields)->assertForbidden();
        Sanctum::actingAs($this->staff);
        $this->getJson($path)->assertNotFound();
        $this->putJson($path, $this->fields)->assertForbidden();
        Sanctum::actingAs($this->admin);
        $this->getJson('/api/assets/xxx')->assertNotFound();
        $this->putJson($path, $this->fields + ['organization_id' => $this->foreign,
            'assigned_user_id' => null, 'status' => 'activo'])->assertUnprocessable()
            ->assertJsonValidationErrors(['organization_id', 'assigned_user_id', 'status']);
        $this->assertDatabaseHas('assets', ['id' => $this->asset->id] + $this->fields);
    }

    public function test_uniqueness_is_local_and_foreign_catalog_entries_are_rejected(): void
    {
        $path = '/api/assets/'.$this->asset->id;
        $newCatalog = ['organization_id' => $this->foreign, 'name' => 'Otro'];
        $outside = ['location_id' => Location::create($newCatalog)->id, 'brand_id' => Brand::create($newCatalog)->id,
            'category_id' => Category::create($newCatalog)->id];
        Asset::create(['organization_id' => $this->foreign, 'code' => 'OTRA', 'serial_number' => 'OTRA-S'] + $outside + $this->fields);
        Asset::create(['organization_id' => $this->admin->organization_id, 'code' => 'OCUPADO', 'serial_number' => 'OCUPADA'] + $this->fields);
        Sanctum::actingAs($this->admin);
        $this->putJson($path, $outside + $this->fields)->assertUnprocessable()->assertJsonValidationErrors(array_keys($outside));
        $this->putJson($path, ['code' => 'OCUPADO', 'serial_number' => 'OCUPADA',
            'purchase_date' => '2026-02-31'] + $this->fields)->assertUnprocessable()
            ->assertJsonValidationErrors(['code', 'serial_number', 'purchase_date']);
        $this->putJson($path, ['code' => 'OTRA', 'serial_number' => 'OTRA-S'] + $this->fields)->assertOk();
        $this->deleteJson($path)->assertOk();
        $this->getJson($path)->assertNotFound();
        $this->putJson($path, $this->fields)->assertNotFound();
    }
}
