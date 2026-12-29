<?php

namespace Tests\Feature;

use App\Models\Asset;
use App\Models\Brand;
use App\Models\Category;
use App\Models\Location;
use App\Models\Organization;
use App\Models\User;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\TestCase;

class CatalogCacheTest extends TestCase
{
    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $port = getenv('SYSBASE_TEST_REDIS_PORT');
        if (! $port) {
            $this->markTestSkipped('Indica SYSBASE_TEST_REDIS_PORT para probar con Redis local.');
        }

        $db = DB::connection();
        if ($db->getDatabaseName() !== ':memory:' && ! str_ends_with($db->getDatabaseName(), '_test')) {
            $this->markTestSkipped('Usa una base temporal de pruebas con sufijo _test.');
        }

        config([
            'app.key' => 'base64:'.base64_encode(random_bytes(32)),
            'catalogs.enabled' => true,
            'catalogs.ttl' => 30,
            'database.redis.client' => 'predis',
            'database.redis.options.prefix' => 'test:'.Str::uuid().':',
            'database.redis.cache' => [
                'host' => '127.0.0.1', 'port' => (int) $port, 'database' => 1, 'timeout' => 0.3,
            ],
        ]);
        $this->artisan('migrate')->assertExitCode(0);
        $this->admin = $this->person();
    }

    private function person(?int $org = null, string $role = 'admin_ti'): User
    {
        return User::withoutEvents(fn () => User::create([
            'organization_id' => $org ?? Organization::create(['company_name' => 'Escuela'])->id,
            'email' => Str::uuid().'@example.test', 'name' => 'Prueba',
            'password' => 'test-only', 'role' => $role,
        ]));
    }

    public function test_catalogs_and_queries_are_isolated_by_organization(): void
    {
        $other = $this->person();
        $this->getJson('/api/categories')->assertUnauthorized();
        foreach (['categories', 'locations', 'brands'] as $name) {
            $path = '/api/'.$name;
            $field = $name === 'categories' ? '0.name' : 'data.0.name';
            $this->actingAs($this->admin, 'sanctum');
            $this->postJson($path, ['name' => 'Org A'])->assertCreated();
            $a = $this->getJson($path)->assertOk()->assertHeader('X-Catalog-Cache', 'MISS')
                ->assertJsonPath($field, 'Org A');
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->getJson($path)->assertOk()->assertHeader('X-Catalog-Cache', 'HIT')
                ->assertExactJson($a->json());
            $this->assertCount(0, DB::getQueryLog());
            DB::disableQueryLog();

            $this->actingAs($other, 'sanctum');
            $this->getJson($path.'?organization_id='.$this->admin->organization_id)
                ->assertHeader('X-Catalog-Cache', 'MISS')
                ->assertExactJson($name === 'categories' ? [] : ['data' => []]);
            $this->getJson($path)->assertHeader('X-Catalog-Cache', 'HIT');
            $this->postJson($path, ['name' => 'Org B'])->assertCreated();
            $this->getJson($path)->assertHeader('X-Catalog-Cache', 'MISS')->assertJsonPath($field, 'Org B');
            $this->actingAs($this->admin, 'sanctum')->getJson($path)
                ->assertHeader('X-Catalog-Cache', 'HIT')->assertJsonPath($field, 'Org A');
        }

        $this->admin->organization_id = null;
        $this->getJson('/api/categories')->assertForbidden();
        $this->getJson('/api/brands')->assertForbidden();
        $this->getJson('/api/locations')->assertForbidden();
    }

    public function test_edits_and_deletions_clear_only_the_relevant_list(): void
    {
        $this->actingAs($this->admin, 'sanctum');
        foreach (['categories' => Category::class, 'locations' => Location::class, 'brands' => Brand::class] as $name => $model) {
            $path = '/api/'.$name;
            $item = $model::create(['name' => 'Antes', 'organization_id' => $this->admin->organization_id]);
            $this->getJson($path)->assertHeader('X-Catalog-Cache', 'MISS');
            $this->putJson($path.'/'.$item->id, ['name' => 'Después'])->assertOk();
            $this->getJson($path)->assertHeader('X-Catalog-Cache', 'MISS')
                ->assertJsonFragment(['name' => 'Después']);
            $this->deleteJson($path.'/'.$item->id)->assertOk();
            $this->getJson($path)->assertHeader('X-Catalog-Cache', 'MISS')
                ->assertExactJson($name === 'categories' ? [] : ['data' => []]);
        }
    }

    public function test_mobile_category_names_and_asset_counts_stay_current(): void
    {
        $org = $this->admin->organization_id;
        $employee = $this->person($org, 'responsable');
        $other = $this->person($org, 'responsable');
        $category = Category::create(['name' => 'Laptop', 'organization_id' => $org]);
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/categories')->assertJsonPath('0.assets_count', 0);
        Auth::forgetGuards();
        $asset = DB::transaction(fn () => Asset::create([
            'organization_id' => $org, 'assigned_user_id' => $employee->id,
            'category_id' => $category->id, 'code' => 'EQ-1', 'status' => 'activo',
        ]));
        $this->actingAs($employee, 'sanctum')->getJson('/api/employee/assets')
            ->assertHeader('X-Catalog-Cache', 'MISS')->assertJsonPath('0.type', 'Laptop');
        $this->getJson('/api/categories')->assertHeader('X-Catalog-Cache', 'HIT')->assertJsonPath('0.assets_count', 1);
        $this->actingAs($other, 'sanctum')->getJson('/api/employee/assets')->assertExactJson([]);
        $category->update(['name' => 'Portátil']);
        $this->actingAs($employee, 'sanctum')->getJson('/api/employee/assets')
            ->assertHeader('X-Catalog-Cache', 'MISS')->assertJsonPath('0.type', 'Portátil');
        Auth::forgetGuards();
        $asset->delete();
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/categories')
            ->assertHeader('X-Catalog-Cache', 'MISS')->assertJsonPath('0.assets_count', 0);
        Auth::forgetGuards();
        $asset->restore();
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/categories')
            ->assertHeader('X-Catalog-Cache', 'MISS')->assertJsonPath('0.assets_count', 1);
    }

    public function test_rollback_and_expiration(): void
    {
        $org = $this->admin->organization_id;
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/brands')->assertHeader('X-Catalog-Cache', 'MISS');
        $redis = Redis::connection('cache');
        $key = "sysbase:catalogs:v1:org:{$org}:brands";
        $this->assertGreaterThan(0, $redis->ttl($key));
        $this->assertLessThanOrEqual(30, $redis->ttl($key));
        DB::beginTransaction();
        try {
            Brand::create(['name' => 'Temporal', 'organization_id' => $org]);
            $this->getJson('/api/brands')->assertHeader('X-Catalog-Cache', 'BYPASS')
                ->assertJsonFragment(['name' => 'Temporal']);
        } finally {
            DB::rollBack();
        }
        $this->getJson('/api/brands')->assertHeader('X-Catalog-Cache', 'HIT')->assertExactJson(['data' => []]);
        $redis->expire($key, 0);
        $this->getJson('/api/brands')->assertHeader('X-Catalog-Cache', 'MISS');
    }

    public function test_command_reports_hits_and_respects_disabled_cache(): void
    {
        $args = ['organizacion' => $this->admin->organization_id];
        $this->artisan('catalogos:verificar', $args)->expectsOutputToContain('Redis respondió')->assertExitCode(0);
        config(['catalogs.enabled' => false]);
        $this->artisan('catalogos:verificar', $args)->assertExitCode(1);
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/categories')
            ->assertOk()->assertHeader('X-Catalog-Cache', 'BYPASS');
    }

    public function test_invalidation_during_a_read_prevents_republishing_stale_rows(): void
    {
        $org = $this->admin->organization_id;
        $brand = Brand::create(['organization_id' => $org, 'name' => 'Anterior']);
        $changed = false;
        DB::listen(function ($query) use ($brand, &$changed) {
            if (! $changed && str_contains($query->sql, 'from "brands"')) {
                $changed = true;
                $brand->update(['name' => 'Actual']);
            }
        });
        $this->actingAs($this->admin, 'sanctum')->getJson('/api/brands')->assertHeader('X-Catalog-Cache', 'BYPASS');
        $this->getJson('/api/brands')->assertHeader('X-Catalog-Cache', 'MISS')->assertJsonPath('data.0.name', 'Actual');
        $this->getJson('/api/brands')->assertHeader('X-Catalog-Cache', 'HIT')->assertJsonPath('data.0.name', 'Actual');
    }

    public function test_database_still_works_if_redis_is_unavailable(): void
    {
        config(['database.redis.cache.port' => 1]);
        $this->actingAs($this->admin, 'sanctum');
        $this->postJson('/api/locations', ['name' => 'Aula A'])->assertCreated();
        $this->getJson('/api/locations')->assertOk()->assertHeader('X-Catalog-Cache', 'BYPASS')
            ->assertJsonPath('data.0.name', 'Aula A');
    }
}
