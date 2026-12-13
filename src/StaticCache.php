<?php

namespace Kirschbaum\PowerJoins;

use Illuminate\Database\Eloquent\Model;
use WeakMap;

class StaticCache
{
    /**
     * The table aliases used by the models of the current queries.
     *
     * @var WeakMap<Model, string|array<int, string|null>>
     */
    public static WeakMap $powerJoinAliasesCache;

    public static function getTableOrAliasForModel(Model $model): string
    {
        static::$powerJoinAliasesCache ??= new WeakMap();

        return static::$powerJoinAliasesCache[$model] ?? $model->getTable();
    }

    public static function setTableAliasForModel(Model $model, $alias): void
    {
        static::$powerJoinAliasesCache ??= new WeakMap();

        static::$powerJoinAliasesCache[$model] = $alias;
    }

    public static function clear(): void
    {
        static::$powerJoinAliasesCache = new WeakMap();
    }
}
