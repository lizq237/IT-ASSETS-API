<?php

namespace App\Observers;

use App\Models\Asset;
use App\Services\CatalogCache;
use Illuminate\Database\Eloquent\Model;

final class CatalogObserver
{
    public function __construct(private CatalogCache $cache) {}

    public function created(Model $model): void
    {
        $this->invalidate($model);
    }

    public function updated(Model $model): void
    {
        // Las asignaciones y los cambios de estado no cambian assets_count.
        if ($model instanceof Asset && ! $model->wasChanged(['category_id', 'organization_id', 'deleted_at'])) {
            return;
        }

        $this->invalidate($model);
    }

    public function deleted(Model $model): void
    {
        $this->invalidate($model);
    }

    private function invalidate(Model $model): void
    {
        if (! config('catalogs.enabled')) {
            return;
        }

        $catalog = $model instanceof Asset ? 'categories' : $model->getTable();
        $orgs = array_unique(array_filter([
            $model->getRawOriginal('organization_id'),
            $model->organization_id,
        ]));

        // Si la operación se revierte, el catálogo existente sigue siendo válido.
        $model->getConnection()->afterCommit(function () use ($catalog, $orgs) {
            foreach ($orgs as $org) {
                $this->cache->forget((int) $org, $catalog);
            }
        });
    }
}
