<?php

namespace App\Console\Commands;

use App\Models\Organization;
use App\Services\CatalogCache;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class CheckCatalogCache extends Command
{
    protected $signature = 'catalogos:verificar {organizacion : ID de la organización}';

    protected $description = 'Comprueba las lecturas de Redis sin borrar datos ni mostrar registros.';

    public function handle(CatalogCache $cache): int
    {
        $org = (int) $this->argument('organizacion');
        if ($org < 1 || ! Organization::whereKey($org)->exists()) {
            $this->error('Esa organización no existe en la base actual.');

            return self::FAILURE;
        }
        if (! config('catalogs.enabled')) {
            $this->error('Activa CATALOG_CACHE_ENABLED=true y ejecuta php artisan config:clear.');

            return self::FAILURE;
        }

        $rows = [];
        $ok = true;
        DB::enableQueryLog();
        try {
            foreach (['categories' => 'Categorías', 'brands' => 'Marcas', 'locations' => 'Ubicaciones'] as $method => $title) {
                DB::flushQueryLog();
                [, $first] = $cache->{$method}($org);
                $initialQueries = count(DB::getQueryLog());

                DB::flushQueryLog();
                [, $second] = $cache->{$method}($org);
                $queries = count(DB::getQueryLog());
                $rows[] = [$title, $first, $initialQueries, $second, $queries];
                if ($first === 'BYPASS' || $second !== 'HIT' || $queries > 0) {
                    $ok = false;
                }
            }
        } finally {
            DB::disableQueryLog();
            DB::flushQueryLog();
        }

        $this->table(['Catálogo', 'Lectura 1', 'SQL 1', 'Lectura 2', 'SQL 2'], $rows);
        if (! $ok) {
            $this->warn('Revisa Docker, REDIS_CLIENT, el puerto y storage/logs/laravel.log.');

            return self::FAILURE;
        }

        $this->info('Redis respondió a las tres segundas lecturas sin consultar los catálogos en SQL.');

        return self::SUCCESS;
    }
}
