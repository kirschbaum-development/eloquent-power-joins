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
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;
use WeakMap;
use WeakReference;

class JoinsHelper
{
    public static WeakMap $instances;

    /**
     * Cache to determine which query model belongs to which query.
     * This is used to determine if a query is a clone of another
     * query and therefore if we should refresh the model in it.
     *
     * The keys are the model objects, and the value is a reference to the
     * associated Eloquent builder. PHP can reuse the ID of a freed object.
     *
     * @var WeakMap<Model, WeakReference<Builder>>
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

        $this->joinRelationshipCache = new WeakMap();
    }

    public static function make($model): static
    {
        static::$instances ??= new WeakMap();

        return static::$instances[$model] ??= new self();
    }

    /**
     * Cache to not join the same relationship twice. It has the positions of the
     * joins of each relationship, and the position of their first binding.
     *
     * @var WeakMap<Model, array<string, array{joins: int[], offset: int}>>
     */
    private WeakMap $joinRelationshipCache;

    /**
     * Position of the last join of the latest relationship.
     */
    private int $latestJoin;

    /**
     * Join method map.
     */
    public static $joinMethodsMap = [
        'join' => 'powerJoin',
        'leftJoin' => 'leftPowerJoin',
        'rightJoin' => 'rightPowerJoin',
    ];

    /**
     * Prepare the query for joins, and get the helper of its model.
     */
    public static function prepareQuery(Builder $query): static
    {
        static::ensureModelIsUniqueToQuery($query);
        static::clearCacheBeforeQuery($query);

        if (is_null($query->getSelect())) {
            // The columns of the joined tables would replace the ones of the model.
            $defaultSelect = sprintf('%s.*', static::getMainTableOrAlias($query));
            $query->getQuery()->beforeQuery(function ($queryBuilder) use ($defaultSelect) {
                if (is_null($queryBuilder->columns) || $queryBuilder->columns === ['*']) {
                    $queryBuilder->columns = [$defaultSelect];
                }
            });
        }

        return static::make($query->getModel());
    }

    /**
     * Ensure that any query model can only belong to
     * maximum one query, e.g. because of cloning.
     */
    public static function ensureModelIsUniqueToQuery($query): void
    {
        static::$modelQueryDictionary ??= new WeakMap();

        $originalModel = $query->getModel();

        if (
            isset(static::$modelQueryDictionary[$originalModel])
            && static::$modelQueryDictionary[$originalModel]->get() !== $query
        ) {
            // If the model is already associated with another query, we need to clone the model.
            // This can happen if a certain query, *before having interacted with the library
            // `joinRelationship()` method*, was cloned by previous code. It has none of the joins
            // of the other query, so the new model starts with an empty cache of joins.

            // Preserve the from clause (including any alias) before setModel overwrites it
            $originalFrom = $query->getQuery()->from;

            $query->setModel($model = new ($query->getModel()));
            $model->mergeCasts($originalModel->getCasts());

            if ($originalFrom) {
                $query->getQuery()->from = $originalFrom;
            }

            // Link the query to the new model...
            static::$modelQueryDictionary[$model] = WeakReference::create($query);
        } else {
            static::$modelQueryDictionary[$originalModel] = WeakReference::create($query);
        }

        $query->onClone(static function (Builder $query) {
            $originalModel = $query->getModel();
            $originalJoinsHelper = JoinsHelper::make($originalModel);

            // Preserve the from clause (including any alias) before setModel overwrites it
            $originalFrom = $query->getQuery()->from;

            // Ensure the model of the cloned query is unique to the query.
            $query->setModel($model = new $originalModel());
            $model->mergeCasts($originalModel->getCasts());
            static::$modelQueryDictionary[$model] = WeakReference::create($query);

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
        static::$beforeQueryCallbacks ??= new WeakMap();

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

        $alias = static::getRawTableAlias((string) $baseQuery->from->getValue($baseQuery->getGrammar()));

        // fromSub() adds the table prefix to the alias, and the columns get it again.
        return is_null($alias) ? null : Str::chopStart($alias, $baseQuery->getConnection()->getTablePrefix());
    }

    /**
     * Get the alias of a raw table, or null when the SQL is not a single table or a single subquery with "as".
     */
    public static function getRawTableAlias(string $sql): ?string
    {
        // Quoted text can have any parentheses.
        return preg_match('/^\s*(?:[^\s,()]+|(\((?:[^()"\'`]++|\'[^\']*+\'|"[^"]*+"|`[^`]*+`|(?1))*+\)))\s+as\s+["\'\`\[]?([^\s,()"\'\`\]]+)["\'\`\]]?\s*+$/i', $sql, $matches) ? $matches[2] : null;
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
            return $callback;
        }

        $named = $callback[$relationName] ?? null;

        // The relationship name can be the same as a table name.
        if ($this->isCallbackList($named)) {
            return $this->getRelationshipCallback($relation, $relationName, $relatedModel, $named);
        }

        $tables = $this->getJoinedTables($relation, $relatedModel);
        if (count($tables) === 1) {
            return $named ?? $callback[$tables[0]] ?? null;
        }

        if ($named && !in_array($relationName, $tables, true)) {
            $callback[$this->getSingleCallbackTable($relation, $relatedModel)] ??= $named;
        }

        return Arr::only($callback, $tables);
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

    public static function getBaseQuery(Builder|Relation|QueryBuilder $query): QueryBuilder
    {
        return match (true) {
            $query instanceof Relation => $query->getBaseQuery(),
            $query instanceof Builder => $query->getQuery(),
            default => $query,
        };
    }

    /**
     * The operator and the boolean of powerJoinHas() are added to the query as raw SQL, so only known ones are accepted.
     */
    public static function ensureValidComparison(Builder|Relation|QueryBuilder $builder, string $operator, string $boolean): void
    {
        $query = static::getBaseQuery($builder);

        if (!in_array(strtolower($operator), [...$query->operators, ...$query->getGrammar()->getOperators()], true)) {
            throw new InvalidArgumentException("The operator [{$operator}] is not supported.");
        }

        if (!in_array(strtolower($boolean), ['and', 'or', 'and not', 'or not'], true)) {
            throw new InvalidArgumentException("The boolean [{$boolean}] is not supported. Use 'and', 'or', 'and not' or 'or not'.");
        }
    }

    /**
     * Run the callback before the join, to know its aliases and if it uses onlyPivot().
     *
     * Returns the alias (an array of aliases when the relationship joins two tables),
     * the callback for the join, and whether it joins only the pivot table.
     *
     * @return array{string|array{?string, ?string}|null, callable|array|null, bool}
     */
    public function resolveCallback(bool $useAlias, Relation $relation, string $relationName, Model $relatedModel, callable|array|null $callback): array
    {
        if ($relation instanceof HasOneOrManyThrough && $this->isCallbackList($callback) && $callback) {
            // With an array of callbacks, the other table keeps its name, because the rest of the query can use it.
            $useAlias = false;
        }

        $callbacks = $this->getCallbacksByTable($relation, $relatedModel, $callback);
        $aliases = [];
        $onlyPivot = false;

        foreach ($this->getJoinedTables($relation, $relatedModel) as $table) {
            if (!isset($callbacks[$table])) {
                $aliases[] = null;

                continue;
            }

            $callbacks[$table]($fakeJoinCallback = new FakeJoinCallback($relation->getBaseQuery(), 'inner', $table));
            $aliases[] = $fakeJoinCallback->getAlias();
            $onlyPivot = $onlyPivot || ($relation instanceof BelongsToMany && $fakeJoinCallback->onlyPivot);
        }

        if ($onlyPivot) {
            $aliases = [$aliases[1] ?? $aliases[0]];
            $callback = $this->moveCallbacksToPivot($relation, $callbacks);
        }

        $generated = $useAlias ? Arr::wrap($this->generateAliasForRelationship($relation, $relationName)) : [];
        foreach ($aliases as $index => $alias) {
            $aliases[$index] ??= $generated[$index] ?? null;
        }

        if ($onlyPivot) {
            $aliases[] = null;
        }

        if (count($aliases) === 1) {
            return [$aliases[0], $callback, $onlyPivot];
        }

        return [array_filter($aliases) ? $aliases : null, $callback, $onlyPivot];
    }

    /**
     * Get the callbacks of a relationship, using the names of the joined tables as keys.
     */
    private function getCallbacksByTable(Relation $relation, Model $relatedModel, callable|array|null $callback): array
    {
        return is_callable($callback) ? [$this->getSingleCallbackTable($relation, $relatedModel) => $callback] : $callback ?? [];
    }

    /**
     * With onlyPivot() all the callbacks are for the pivot table.
     */
    private function moveCallbacksToPivot(BelongsToMany $relation, array $callbacks): array
    {
        return [$relation->getTable() => function (PowerJoinClause $join) use ($callbacks) {
            foreach ($callbacks as $callback) {
                $callback($join);
            }
        }];
    }

    /**
     * Join a relationship to check its existence. The callback runs once, unless it uses onlyPivot().
     *
     * @return bool Whether it joined only the pivot table
     */
    public function joinForExistence(Builder $builder, Relation $relation, Model $relatedModel, callable|array|null $callback, ?string $morphable): bool
    {
        $query = $builder->getQuery();
        $joins = $query->joins;
        $bindings = $query->bindings['join'];

        $relation->performJoinForEloquentPowerJoins($builder, 'leftPowerJoin', $callback, morphable: $morphable);

        if (!collect($query->joins)->slice(count($joins ?? []))->contains('onlyPivot', true)) {
            return false;
        }

        $query->joins = $joins;
        $query->bindings['join'] = $bindings;
        $callbacks = $this->getCallbacksByTable($relation, $relatedModel, $callback);
        $relation->performJoinForEloquentPowerJoins($builder, 'leftPowerJoin', $this->moveCallbacksToPivot($relation, $callbacks), onlyPivot: true);

        return true;
    }

    /**
     * Get the cache key of a joined relationship. With onlyPivot(), in the new join or in the existing one,
     * the same alias of the pivot table means the same join, whatever the alias of the related table is.
     */
    public function getJoinCacheKey(Builder $builder, string $relationKey, string|array|null $alias, bool $onlyPivot): string
    {
        [$pivotAlias, $relatedAlias] = Arr::wrap($alias) + [null, null];
        $pivotKey = "{$relationKey}|{$pivotAlias}.";

        foreach ($this->joinRelationshipCache[$builder->getModel()] ?? [] as $joinedKey => $joined) {
            if (Str::startsWith($joinedKey, $pivotKey) && ($onlyPivot || $builder->getQuery()->joins[Arr::last($joined['joins'])]->onlyPivot)) {
                return $joinedKey;
            }
        }

        return $pivotKey.$relatedAlias;
    }

    /**
     * Change the joins of the query, or none of them if the change fails.
     */
    public function changeJoins(Builder $builder, Closure $change): void
    {
        $query = $builder->getQuery();
        $joins = $query->joins;
        $bindings = $query->bindings['join'];
        $cache = $this->joinRelationshipCache[$builder->getModel()] ?? [];

        try {
            $change();
        } catch (Throwable $exception) {
            $query->joins = $joins;
            $query->bindings['join'] = $bindings;
            $this->joinRelationshipCache[$builder->getModel()] = $cache;

            throw $exception;
        }
    }

    /**
     * Run the join, unless the relationship was already joined. If the join fails, the query doesn't change.
     *
     * @return bool Whether the relationship was joined now
     */
    public function joinRelationshipOnce(Builder $builder, string $relation, Closure $join): bool
    {
        $model = $builder->getModel();
        $query = $builder->getQuery();
        $isNew = !isset($this->joinRelationshipCache[$model][$relation]);

        if ($isNew) {
            $joins = $query->joins ?? [];
            $offset = count($query->bindings['join']);

            $this->changeJoins($builder, $join);

            $this->joinRelationshipCache[$model] ??= [];
            $this->joinRelationshipCache[$model][$relation] = [
                'joins' => array_keys(array_diff_key($query->joins, $joins)),
                'offset' => $offset,
            ];
        }

        $this->latestJoin = Arr::last($this->joinRelationshipCache[$model][$relation]['joins']);

        return $isNew;
    }

    /**
     * Add the conditions of a callback to a relationship that was already joined.
     */
    public function applyCallbackToJoinedRelationship(Builder $builder, string $cacheKey, Relation $relation, Model $relatedModel, callable|array|null $callback, bool $onlyPivot): void
    {
        $query = $builder->getQuery();
        $joins = $query->joins;

        if (!$onlyPivot && $this->getLatestJoin($builder)->onlyPivot) {
            throw new InvalidArgumentException("The relationship [{$relation->getRelationName()}] was already joined with onlyPivot(). Use another alias for the pivot table to join it again with its related table.");
        }

        if (!$callback) {
            return;
        }

        $callback = $this->getCallbacksByTable($relation, $relatedModel, $callback);
        $bindings = $query->bindings['join'];
        $cache = $this->joinRelationshipCache[$builder->getModel()];
        $offset = $cache[$cacheKey]['offset'];

        foreach ($cache[$cacheKey]['joins'] as $position) {
            $length = $newLength = count($joins[$position]->getBindings());

            if ($joinCallback = $callback[$joins[$position]->tableName] ?? null) {
                // Cloned queries share the join.
                $joins[$position] = $joins[$position]->clone();

                // The main table can have changed since the join was added. The callback can't refer to later joins.
                $queryBeforeJoin = $query->clone();
                $queryBeforeJoin->joins = array_slice($joins, 0, $position);
                $joins[$position]->refreshTableAmbiguity($queryBeforeJoin);

                $joins[$position]->groupOrConditions()->applyCallback(
                    $joinCallback,
                    keepLeadingOr: !method_exists($relation, 'isOneOfMany') || !$relation->isOneOfMany()
                );

                $newBindings = $joins[$position]->getBindings();
                $newLength = count($newBindings);
                array_splice($bindings, $offset, $length, $newBindings);
            }

            $offset += $newLength;
        }

        // The bindings of the next joins have moved.
        $addedBindings = count($bindings) - count($query->bindings['join']);
        $isNext = false;
        foreach ($cache as $key => $joined) {
            $cache[$key]['offset'] += $isNext ? $addedBindings : 0;
            $isNext = $isNext || $key === $cacheKey;
        }

        // The query only changes when all the callbacks have succeeded.
        $query->joins = $joins;
        $query->bindings['join'] = $bindings;
        $this->joinRelationshipCache[$builder->getModel()] = $cache;
    }

    /**
     * Get the join of the table of the latest relationship, which can be from a previous call.
     */
    public function getLatestJoin(Builder $builder): PowerJoinClause
    {
        return $builder->getQuery()->joins[$this->latestJoin];
    }

    public function clear(): void
    {
        $this->joinRelationshipCache = new WeakMap();
    }
}
