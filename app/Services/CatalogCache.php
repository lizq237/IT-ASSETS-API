<?php

namespace App\Services;

use App\Models\Brand;
use App\Models\Category;
use App\Models\Location;
use Closure;
use Illuminate\Cache\RedisLock;
use Illuminate\Redis\Connections\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

final class CatalogCache
{
    public function categories(?int $org): array
    {
        return $this->read($org, 'categories', fn () => Category::where('organization_id', $org)
            ->withCount(['assets' => fn ($q) => $q->where('assets.organization_id', $org)])
            ->latest()->get()->toArray());
    }

    public function brands(?int $org): array
    {
        return $this->read($org, 'brands', fn () => Brand::where('organization_id', $org)
            ->latest()->get()->toArray());
    }

    public function locations(?int $org): array
    {
        return $this->read($org, 'locations', fn () => Location::where('organization_id', $org)
            ->latest()->get()->toArray());
    }

    private function key(int $org, string $catalog): string
    {
        return "sysbase:catalogs:v1:org:{$org}:{$catalog}";
    }

    private function cached(Connection $redis, string $key): ?array
    {
        $json = $redis->get($key);
        if (! is_string($json)) {
            return null;
        }

        $rows = json_decode($json, true);

        return is_array($rows) && array_is_list($rows) ? $rows : null;
    }

    /** Devuelve [filas, resultado de la caché]. Las listas vacías también son válidas. */
    private function read(?int $org, string $catalog, Closure $query): array
    {
        abort_unless($org && $org > 0, 403, 'Necesitas una organización para consultar el catálogo.');
        if (! config('catalogs.enabled') || DB::transactionLevel() > 0) {
            return [$query(), 'BYPASS'];
        }

        $key = $this->key($org, $catalog);
        $lock = null;
        try {
            try {
                $redis = Redis::connection('cache');
                $rows = $this->cached($redis, $key);
                if ($rows !== null) {
                    return [$rows, 'HIT'];
                }

                // Una petición carga la lista. Las que esperaron vuelven a leerla.
                $lock = new RedisLock($redis, $key.':lock', 10);
                $lock->betweenBlockedAttemptsSleepFor(30)->block(2);
                $rows = $this->cached($redis, $key);
                if ($rows !== null) {
                    return [$rows, 'HIT'];
                }
            } catch (Throwable $error) {
                $this->warn($key, $error);

                return [$query(), 'BYPASS'];
            }

            // El manejo de errores de Redis no oculta ni repite consultas SQL.
            $rows = $query();
            try {
                // Si hubo un cambio en PostgreSQL durante la lectura, se eliminó
                // el bloqueo. Verificar y escribir en una sola operación de Redis.
                $saved = $redis->eval(<<<'LUA'
                    if redis.call('GET', KEYS[1]) ~= ARGV[1] then return 0 end
                    redis.call('SETEX', KEYS[2], ARGV[2], ARGV[3])
                    return 1
                    LUA, 2, $key.':lock', $key, $lock->owner(), config('catalogs.ttl'),
                    json_encode($rows, JSON_THROW_ON_ERROR));

                return [$rows, $saved ? 'MISS' : 'BYPASS'];
            } catch (Throwable $error) {
                $this->warn($key, $error);

                return [$rows, 'BYPASS'];
            }
        } finally {
            try {
                $lock?->release();
            } catch (Throwable $error) {
                $this->warn($key, $error);
            }
        }
    }

    public function forget(int $org, string $catalog): void
    {
        if (! config('catalogs.enabled') || $org < 1) {
            return;
        }

        $key = $this->key($org, $catalog);
        try {
            Redis::connection('cache')->del($key, $key.':lock');
        } catch (Throwable $error) {
            $this->warn($key, $error);
        }
    }

    private function warn(string $key, Throwable $error): void
    {
        Log::warning('Redis no disponible para el catálogo.', [
            'key' => $key, 'error' => $error::class,
        ]);
    }
}
