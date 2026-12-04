<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Category;
use App\Models\Organization;
use App\Models\User;
use App\Services\AssetHistory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class AssetHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function fixtures(): array
    {
        $org = Organization::create(['company_name' => 'Organización A']);
        $otherOrg = Organization::create(['company_name' => 'Organización B']);
        $admin = User::create(['name' => 'Admin A', 'email' => 'admin@example.test', 'password' => 'test-password', 'role' => 'admin_ti', 'organization_id' => $org->id]);
        $responsible = User::create(['name' => 'Responsable A', 'email' => 'responsible@example.test', 'password' => 'test-password', 'role' => 'responsable', 'organization_id' => $org->id]);
        $tech = User::create(['name' => 'Técnico A', 'email' => 'tech@example.test', 'password' => 'test-password', 'role' => 'tecnico', 'organization_id' => $org->id]);
        $category = Category::create(['name' => 'Laptop', 'organization_id' => $org->id]);
        $otherCategory = Category::create(['name' => 'Laptop', 'organization_id' => $otherOrg->id]);
        $foreign = Asset::create(['organization_id' => $otherOrg->id, 'category_id' => $otherCategory->id, 'code' => 'OTHER-01', 'status' => 'activo']);
        return [$admin, $responsible, $tech, $category, $foreign];
    }

    public function test_history_combines_audit_and_ticket_events_without_cross_tenant_access(): void
    {
        [$admin, $responsible, $tech, $category, $foreign] = $this->fixtures();
        Sanctum::actingAs($admin);
        $this->travelTo(Carbon::parse('2026-12-01 10:00:00', 'UTC'));
        $created = $this->postJson('/api/assets', ['category_id' => $category->id, 'code' => 'HISTORY-01', 'model' => 'Laptop', 'status' => 'activo'])->assertCreated();
        $id = $created->json('asset.id');
        $this->travel(1)->minutes();
        $this->postJson("/api/assets/$id/assign", ['user_id' => $responsible->id])->assertOk();
        $this->travel(1)->minutes();
        $this->postJson("/api/assets/$id/assign", ['user_id' => $tech->id])->assertOk();
        $this->travel(1)->minutes();
        $this->patchJson("/api/assets/$id/status", ['status' => 'mantenimiento'])->assertOk();
        $this->patchJson("/api/assets/$id/status", ['status' => 'mantenimiento'])->assertOk();
        $this->assertDatabaseCount('asset_audit_events', 4);

        // Se simula solamente la lectura de MongoDB. El resto usa HTTP y SQLite reales.
        $this->partialMock(AssetHistory::class, function ($mock) use ($responsible, $tech) {
            $mock->shouldReceive('ticketsFor')->once()->andReturn(collect([(object) [
                'id' => 'test-ticket', 'user_id' => $responsible->id, 'title' => 'Pantalla',
                'created_at' => Carbon::parse('2026-12-01T10:04:00Z'), 'status' => 'resuelto',
                'resolved_at' => Carbon::parse('2026-12-01T10:05:00Z'),
                'status_history' => [[ 'from_status' => 'abierto', 'to_status' => 'resuelto',
                    'user_name' => $tech->name, 'created_at' => '2026-12-01T10:05:00Z' ]],
                'comments' => [],
            ]]));
        });
        $response = $this->getJson("/api/assets/$id/history")->assertOk()->assertJsonCount(6, 'data');
        $this->assertSame(['ticket_resuelto', 'ticket_abierto', 'mantenimiento', 'transferencia', 'asignacion', 'alta'], array_column($response->json('data'), 'type'));
        $response->assertJsonPath('data.0.responsible', $tech->name);
        $this->getJson('/api/assets/'.$foreign->id.'/history')->assertNotFound();
        $this->travelBack();
    }

    public function test_report_pdf_and_role_restriction(): void
    {
        [$admin, $responsible] = $this->fixtures();
        Sanctum::actingAs($admin);
        $response = $this->get('/api/reports/export/pdf?tipo=inventario');
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->getJson('/api/reports/export/pdf?tipo=incorrecto')->assertUnprocessable();
        Sanctum::actingAs($responsible);
        $this->getJson('/api/reports/export/pdf')->assertForbidden();
    }
}
