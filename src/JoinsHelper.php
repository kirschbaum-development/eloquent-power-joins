<?php

namespace Kirschbaum\PowerJoins;

use Closure;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use WeakMap;

class JoinsHelper
{
    public static WeakMap $instances;

    /**
     * Cache to determine which query model belongs to which query.
     * This is used to determine if a query is a clone of another
     * query and therefore if we should refresh the model in it.
     *
     * The keys are the model objects, and the value is the spl
     * object ID of the associated Eloquent builder instance.
     */
    public static WeakMap $modelQueryDictionary;

    /**
     * An array of `beforeQuery` callbacks that
     * are registered by the library.
     */
    public static WeakMap $beforeQueryCallbacks;

    protected function __construct()
    {
        static::$instances ??= new WeakMap();
        static::$modelQueryDictionary ??= new WeakMap();
        static::$beforeQueryCallbacks ??= new WeakMap();

        $this->joinRelationshipCache = new WeakMap();
    }

    public static function make($model): static
    {
        static::$instances ??= new WeakMap();

        return static::$instances[$model] ??= new self();
    }

    /**
     * Cache to not join the same relationship twice. It has the joins of
     * each relationship, and the position of their first binding.
     *
     * @var WeakMap<Model, array<string, array{joins: PowerJoinClause[], offset: int}>>
     */
    private WeakMap $joinRelationshipCache;

    /**
     * Join method map.
     */
    public static $joinMethodsMap = [
        'join' => 'powerJoin',
        'leftJoin' => 'leftPowerJoin',
        'rightJoin' => 'rightPowerJoin',
    ];

    /**
     * Ensure that any query model can only belong to
     * maximum one query, e.g. because of cloning.
     */
    public static function ensureModelIsUniqueToQuery($query): void
    {
        $originalModel = $query->getModel();

        $querySplObjectId = spl_object_id($query);

        if (
            isset(static::$modelQueryDictionary[$originalModel])
            && static::$modelQueryDictionary[$originalModel] !== $querySplObjectId
        ) {
            // If the model is already associated with another query, we need to clone the model.
            // This can happen if a certain query, *before having interacted with the library
            // `joinRelationship()` method*, was cloned by previous code.

            // Preserve the from clause (including any alias) before setModel overwrites it
            $originalFrom = $query->getQuery()->from;

            $query->setModel($model = new ($query->getModel()));
            $model->mergeCasts($originalModel->getCasts());

            if ($originalFrom) {
                $query->getQuery()->from = $originalFrom;
            }

            // Link the Spl Object ID of the query to the new model...
            static::$modelQueryDictionary[$model] = $querySplObjectId;

            // If there is a `JoinsHelper` with a cache associated with the old model,
            // we will copy the cache over to the new fresh model clone added to it.
            $originalJoinsHelper = JoinsHelper::make($originalModel);
            $joinsHelper = JoinsHelper::make($model);

            $joinsHelper->joinRelationshipCache[$model] = $originalJoinsHelper->joinRelationshipCache[$originalModel] ?? [];
        } else {
            static::$modelQueryDictionary[$originalModel] = $querySplObjectId;
        }

        $query->onClone(static function (Builder $query) {
            $originalModel = $query->getModel();
            $originalJoinsHelper = JoinsHelper::make($originalModel);

            // Preserve the from clause (including any alias) before setModel overwrites it
            $originalFrom = $query->getQuery()->from;

            // Ensure the model of the cloned query is unique to the query.
            $query->setModel($model = new $originalModel());
            $model->mergeCasts($originalModel->getCasts());

            // Restore the original from clause if it was set
            if ($originalFrom) {
                $query->getQuery()->from = $originalFrom;
            }

            // Update any `beforeQueryCallbacks` to link to the new `$this` as Eloquent Query,
            // otherwise the reference to the current Eloquent query goes wrong. These query
            // callbacks are stored on the `QueryBuilder` instance and therefore do not get
            // an instance of Eloquent Builder passed, but an instance of `QueryBuilder`.
            foreach ($query->getQuery()->beforeQueryCallbacks as $key => $beforeQueryCallback) {
                /** @var Closure $beforeQueryCallback */
                if (isset(static::$beforeQueryCallbacks[$beforeQueryCallback])) {
                    static::$beforeQueryCallbacks[$query->getQuery()->beforeQueryCallbacks[$key] = $beforeQueryCallback->bindTo($query)] = true;
                }
            }

            $joinsHelper = JoinsHelper::make($model);

            $joinsHelper->joinRelationshipCache[$model] = $originalJoinsHelper->joinRelationshipCache[$originalModel] ?? [];
        });
    }

    public static function clearCacheBeforeQuery($query): void
    {
        $beforeQueryCallback = function () {
            /* @var Builder $this */
            JoinsHelper::make($this->getModel())->clear();
        };

        $query->getQuery()->beforeQuery(
            $beforeQueryCallback = $beforeQueryCallback->bindTo($query)
        );

        static::$beforeQueryCallbacks[$beforeQueryCallback] = true;
    }

    /**
     * Get the alias of the main table (e.g. "posts as p") from the query.
     */
    public static function getMainTableAlias($query): ?string
    {
        $baseQuery = $query->getQuery();

        if (!$baseQuery->from instanceof Expression) {
            return is_string($baseQuery->from) && preg_match('/^.+\s+as\s+["\'\`]?(.+?)["\'\`]?$/i', $baseQuery->from, $matches) ? $matches[1] : null;
        }

        // Raw SQL has an alias when it is a single table or a single subquery.
        $sql = (string) $baseQuery->from->getValue($baseQuery->getGrammar());
        if (!preg_match('/^\s*(?:[^\s,()]+|(\((?:[^()]++|(?1))*+\)))\s+as\s+["\'\`\[]?([^\s,()"\'\`\]]+)["\'\`\]]?\s*$/i', $sql, $matches)) {
            return null;
        }

        // fromSub() adds the table prefix to the alias, and the columns get it again.
        return Str::chopStart($matches[2], $baseQuery->getConnection()->getTablePrefix());
    }

    /**
     * Get the name that the query uses for its main table.
     */
    public static function getMainTableOrAlias($query): string
    {
        return static::getMainTableAlias($query) ?? $query->getModel()->getTable();
    }

    /**
     * The next relationship needs the related table, which onlyPivot() leaves out.
     */
    public function ensureLastRelationship(string $relationships, string $path): void
    {
        if ($relationships !== $path) {
            throw new InvalidArgumentException("The relationship [{$path}] can't use onlyPivot(), because [{$relationships}] needs its related table.");
        }
    }

    /**
     * Turn the aliases given as strings into callbacks.
     */
    public function formatJoinCallback($callback)
    {
        if (is_string($callback)) {
            return function ($join) use ($callback) {
                $join->as($callback);
            };
        }

        return $this->isCallbackList($callback) ? array_map($this->formatJoinCallback(...), $callback) : $callback;
    }

    /**
     * Get the callback of the last relationship in a nested path.
     */
    public function getNestedCallback(?array $callbacks, string $path): callable|array|null
    {
        return $callbacks[$path] ?? $callbacks[Str::afterLast($path, '.')] ?? null;
    }

    /**
     * Get the callback of a relationship. With two joined tables, it can be an array using their names as keys.
     *
     * An array of callbacks can be shared by many joins, so the keys of other relationships are left out.
     */
    public function getRelationshipCallback(Relation $relation, string $relationName, Model $relatedModel, callable|array|null $callback): callable|array|null
    {
        if (!$this->isCallbackList($callback)) {
            return $this->moveCallbackToPivot($relation, $relatedModel, $callback);
        }

        $named = $callback[$relationName] ?? null;

        // The relationship name can be the same as a table name.
        if ($this->isCallbackList($named)) {
            return $this->getRelationshipCallback($relation, $relationName, $relatedModel, $named);
        }

        $tables = $this->getJoinedTables($relation, $relatedModel);
        if (count($tables) === 1) {
            return $named;
        }

        if ($named && !in_array($relationName, $tables, true)) {
            $callback[$this->getSingleCallbackTable($relation, $relatedModel)] ??= $named;
        }

        return $this->moveCallbackToPivot($relation, $relatedModel, Arr::only($callback, $tables));
    }

    /**
     * A callback that uses onlyPivot() is for the pivot table, and `false` skips the join of the related table.
     */
    private function moveCallbackToPivot(Relation $relation, Model $relatedModel, callable|array|null $callback): callable|array|null
    {
        $table = $relatedModel->getTable();
        $relatedCallback = is_callable($callback) ? $callback : $callback[$table] ?? null;

        if (!$relation instanceof BelongsToMany || !$relatedCallback || !$this->runFakeCallback($relation, $table, $relatedCallback)->onlyPivot) {
            return $callback;
        }

        $pivotCallback = is_callable($callback) ? null : $callback[$relation->getTable()] ?? null;

        return [
            $relation->getTable() => function (PowerJoinClause $join) use ($pivotCallback, $relatedCallback) {
                if ($pivotCallback) {
                    $pivotCallback($join);
                }

                $relatedCallback($join);
            },
            $table => false,
        ];
    }

    /**
     * Whether the callback leaves out the related table of a many to many relationship.
     */
    public static function joinsOnlyPivot(Model $relatedModel, callable|array|null $callback): bool
    {
        return is_array($callback) && ($callback[$relatedModel->getTable()] ?? null) === false;
    }

    private function isCallbackList(mixed $callback): bool
    {
        return is_array($callback) && !is_callable($callback);
    }

    /**
     * Get the table of a callback without a table name: the related table of many to many relationships, and the first table of the others.
     */
    private function getSingleCallbackTable(Relation $relation, Model $relatedModel): string
    {
        return $this->getJoinedTables($relation, $relatedModel)[$relation instanceof BelongsToMany ? 1 : 0];
    }

    /**
     * Get the tables joined by a relationship, in the order of the joins.
     *
     * @return string[]
     */
    private function getJoinedTables(Relation $relation, Model $relatedModel): array
    {
        return match (true) {
            $relation instanceof BelongsToMany => [$relation->getTable(), $relatedModel->getTable()],
            $relation instanceof HasOneOrManyThrough => [$relation->getThroughParent()->getTable(), $relatedModel->getTable()],
            default => [$relatedModel->getTable()],
        };
    }

    public function generateAliasForRelationship(Relation $relation, string $relationName): array|string
    {
        if ($relation instanceof BelongsToMany || $relation instanceof HasOneOrManyThrough) {
            return [
                md5($relationName.'table1'.uniqid('', true)),
                md5($relationName.'table2'.uniqid('', true)),
            ];
        }

        return md5($relationName.uniqid('', true));
    }

    /**
     * Get the model being joined. A morphTo relationship only knows it through the morphable class.
     */
    public function getRelatedModel(Relation $relation, ?string $morphable): Model
    {
        return $relation instanceof MorphTo && $morphable ? new $morphable() : $relation->getModel();
    }

    /**
     * Get the alias of the joined table, or an array of aliases when the relationship joins two tables.
     *
     * @return string|array{?string, ?string}|null
     */
    public function getAliasName(bool $useAlias, Relation $relation, string $relationName, Model $relatedModel, callable|array|null $callback): string|array|null
    {
        $tables = $this->getJoinedTables($relation, $relatedModel);

        if (is_callable($callback)) {
            $callback = [$this->getSingleCallbackTable($relation, $relatedModel) => $callback];
        } elseif ($relation instanceof HasOneOrManyThrough && $callback) {
            // With an array of callbacks, the other table keeps its name.
            $useAlias = false;
        }

        $generated = $useAlias ? Arr::wrap($this->generateAliasForRelationship($relation, $relationName)) : [];
        $aliases = [];

        foreach ($tables as $index => $table) {
            $tableCallback = $callback[$table] ?? null;
            $aliases[] = ($tableCallback ? $this->runFakeCallback($relation, $table, $tableCallback)->getAlias() : null) ?? $generated[$index] ?? null;
        }

        if (count($tables) === 1) {
            return $aliases[0];
        }

        return array_filter($aliases) ? $aliases : null;
    }

    /**
     * Run a callback before the join to know its alias and whether it joins only the pivot table.
     */
    private function runFakeCallback(Relation $relation, string $table, callable $callback): FakeJoinCallback
    {
        $fakeJoinCallback = new FakeJoinCallback($relation->getBaseQuery(), 'inner', $table);

        // Joins inside the callback clear the aliases of the current query.
        $aliases = StaticCache::$powerJoinAliasesCache ?? null;
        $callback($fakeJoinCallback);
        StaticCache::$powerJoinAliasesCache = $aliases ?? new WeakMap();

        return $fakeJoinCallback;
    }

    /**
     * Checks if the relationship was already joined.
     */
    public function relationshipAlreadyJoined($model, string $relation): bool
    {
        return isset($this->joinRelationshipCache[$model][$relation]);
    }

    /**
     * Run the join and mark the relationship as already joined.
     */
    public function joinRelationshipOnce(Builder $builder, string $relation, Closure $join): void
    {
        $query = $builder->getQuery();
        $joins = count($query->joins ?? []);
        $offset = count($query->bindings['join']);

        $join();

        $this->joinRelationshipCache[$builder->getModel()] ??= [];
        $this->joinRelationshipCache[$builder->getModel()][$relation] = ['joins' => array_slice($query->joins, $joins), 'offset' => $offset];
    }

    /**
     * Add the conditions of a callback to a relationship that was already joined.
     */
    public function applyCallbackToJoinedRelationship(Builder $builder, string $cacheKey, Relation $relation, Model $relatedModel, callable|array|null $callback): void
    {
        if (!$callback) {
            return;
        }

        if (is_callable($callback)) {
            $callback = [$this->getSingleCallbackTable($relation, $relatedModel) => $callback];
        }

        $query = $builder->getQuery();
        $cache = $this->joinRelationshipCache[$builder->getModel()];
        $offset = $cache[$cacheKey]['offset'];
        $addedBindings = 0;

        foreach ($cache[$cacheKey]['joins'] as $index => $join) {
            $bindings = count($join->getBindings());
            $position = array_search($join, $query->joins, true);

            if ($position !== false && isset($callback[$join->tableName])) {
                // Cloned queries share the join.
                $query->joins[$position] = $cache[$cacheKey]['joins'][$index] = $join = $join->clone();
                $join->groupOrConditions()->applyCallback(
                    $callback[$join->tableName],
                    keepLeadingOr: !method_exists($relation, 'isOneOfMany') || !$relation->isOneOfMany()
                );

                array_splice($query->bindings['join'], $offset, $bindings, $join->getBindings());
                $addedBindings += count($join->getBindings()) - $bindings;
            }

            $offset += count($join->getBindings());
        }

        // The bindings of the next joins have moved.
        $isNext = false;
        foreach ($cache as $key => $joined) {
            $cache[$key]['offset'] += $isNext ? $addedBindings : 0;
            $isNext = $isNext || $key === $cacheKey;
        }

        $this->joinRelationshipCache[$builder->getModel()] = $cache;
    }

    public function clear(): void
    {
        $this->joinRelationshipCache = new WeakMap();
    }
}
