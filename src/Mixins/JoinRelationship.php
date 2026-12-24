<?php

namespace Kirschbaum\PowerJoins\Mixins;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Illuminate\Database\Query\Expression;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Kirschbaum\PowerJoins\JoinsHelper;
use Kirschbaum\PowerJoins\PowerJoinClause;
use Kirschbaum\PowerJoins\StaticCache;
use WeakMap;

/**
 * @mixin Builder
 *
 * @method \Illuminate\Database\Eloquent\Model getModel()
 *
 * @property Builder $query
 */
class JoinRelationship
{
    /**
     * New clause for making joins, where we pass the model to the joiner class.
     */
    public function powerJoin(): Closure
    {
        return function ($table, $first, $operator = null, $second = null, $type = 'inner', $where = false): static {
            $model = $operator instanceof Model ? $operator : null;
            $join = $this->newPowerJoinClause($this->query, $type, $table, $model);

            // If the first "column" of the join is really a Closure instance the developer
            // is trying to build a join with a complex "on" clause containing more than
            // one condition, so we'll add the join and call a Closure with the query.
            if ($first instanceof Closure) {
                $first($join);

                $this->query->joins[] = $join;

                $this->query->addBinding($join->getBindings(), 'join');
            }

            // If the column is simply a string, we can assume the join simply has a basic
            // "on" clause with a single condition. So we will just build the join with
            // this simple join clauses attached to it. There is not a join callback.
            else {
                $method = $where ? 'where' : 'on';

                $this->query->joins[] = $join->$method($first, $operator, $second);

                $this->query->addBinding($join->getBindings(), 'join');
            }

            return $this;
        };
    }

    /**
     * New clause for making joins, where we pass the model to the joiner class.
     */
    public function leftPowerJoin(): Closure
    {
        return function ($table, $first, $operator = null, $second = null) {
            return $this->powerJoin($table, $first, $operator, $second, 'left');
        };
    }

    /**
     * New clause for making joins, where we pass the model to the joiner class.
     */
    public function rightPowerJoin(): Closure
    {
        return function ($table, $first, $operator = null, $second = null) {
            return $this->powerJoin($table, $first, $operator, $second, 'right');
        };
    }

    public function newPowerJoinClause(): Closure
    {
        return function (QueryBuilder $parentQuery, string $type, string $table, ?Model $model = null) {
            return new PowerJoinClause($parentQuery, $type, $table, $model);
        };
    }

    /**
     * Join the relationship(s).
     */
    public function joinRelationship(): Closure
    {
        return function (
            string $relationName,
            Closure|array|string|null $callback = null,
            string $joinType = 'join',
            bool $useAlias = false,
            bool $disableExtraConditions = false,
            ?string $morphable = null,
        ) {
            if (Str::contains($relationName, '.')) {
                return $this->joinNestedRelationship($relationName, $callback, $joinType, $useAlias, $disableExtraConditions, $morphable);
            }

            $joinType = JoinsHelper::$joinMethodsMap[$joinType] ?? $joinType;
            $useAlias = is_string($callback) ? false : $useAlias;
            $joinHelper = JoinsHelper::prepareQuery($this);
            $callback = $joinHelper->formatJoinCallback($callback);

            $relation = $this->getRelationWithoutConstraintsProxy($relationName);
            $relatedModel = $joinHelper->getRelatedModel($relation, $morphable);
            $relationCallback = $joinHelper->getRelationshipCallback($relation, $relationName, $relatedModel, $callback);
            [$alias, $relationCallback, $onlyPivot] = $joinHelper->resolveCallback(
                // Joining only a morphTo relationship keeps the table name, unless the callback sets an alias.
                $useAlias && !$relation instanceof MorphTo,
                $relation,
                $relationName,
                $relatedModel,
                $relationCallback
            );

            $useAlias = $alias ? true : $useAlias;

            // Different morphable classes are different joins, even if they have the same table.
            $relatedKey = $relation instanceof MorphTo ? $relatedModel::class : $relatedModel->getTable();
            $relationJoinCache = $joinHelper->getJoinCacheKey($this, "{$relatedKey}.{$relationName}", $alias, $onlyPivot);

            $isNew = $joinHelper->joinRelationshipOnce($this, $relationJoinCache, function () use ($relation, $joinType, $relationCallback, $alias, $useAlias, $relatedModel, $disableExtraConditions, $morphable, $onlyPivot) {
                if ($useAlias) {
                    StaticCache::setTableAliasForModel($relatedModel, $alias);
                }

                $relation->performJoinForEloquentPowerJoins(
                    builder: $this,
                    joinType: $joinType,
                    callback: $relationCallback,
                    alias: $alias,
                    disableExtraConditions: $disableExtraConditions,
                    morphable: $morphable,
                    onlyPivot: $onlyPivot,
                );

                // Clear only the related model's alias from cache after join is performed
                if ($useAlias) {
                    unset(StaticCache::$powerJoinAliasesCache[$relatedModel]);
                }
            });

            if (!$isNew) {
                $joinHelper->applyCallbackToJoinedRelationship($this, $relationJoinCache, $relation, $relatedModel, $relationCallback, $onlyPivot);
            }

            return $this;
        };
    }

    /**
     * Join the relationship(s) using table aliases.
     */
    public function joinRelationshipUsingAlias(): Closure
    {
        return function (string $relationName, Closure|array|string|null $callback = null, bool $disableExtraConditions = false, ?string $morphable = null) {
            return $this->joinRelationship($relationName, $callback, 'join', true, $disableExtraConditions, morphable: $morphable);
        };
    }

    /**
     * Left join the relationship(s) using table aliases.
     */
    public function leftJoinRelationshipUsingAlias(): Closure
    {
        return function (string $relationName, Closure|array|string|null $callback = null, bool $disableExtraConditions = false, ?string $morphable = null) {
            return $this->joinRelationship($relationName, $callback, 'leftJoin', true, $disableExtraConditions, morphable: $morphable);
        };
    }

    /**
     * Right join the relationship(s) using table aliases.
     */
    public function rightJoinRelationshipUsingAlias(): Closure
    {
        return function (string $relationName, Closure|array|string|null $callback = null, bool $disableExtraConditions = false, ?string $morphable = null) {
            return $this->joinRelationship($relationName, $callback, 'rightJoin', true, $disableExtraConditions, morphable: $morphable);
        };
    }

    public function joinRelation(): Closure
    {
        return function (
            string $relationName,
            Closure|array|string|null $callback = null,
            string $joinType = 'join',
            bool $useAlias = false,
            bool $disableExtraConditions = false,
            ?string $morphable = null,
        ) {
            return $this->joinRelationship($relationName, $callback, $joinType, $useAlias, $disableExtraConditions, morphable: $morphable);
        };
    }

    public function leftJoinRelationship(): Closure
    {
        return function (string $relationName, Closure|array|string|null $callback = null, bool $useAlias = false, bool $disableExtraConditions = false, ?string $morphable = null) {
            return $this->joinRelationship($relationName, $callback, 'leftJoin', $useAlias, $disableExtraConditions, morphable: $morphable);
        };
    }

    public function leftJoinRelation(): Closure
    {
        return function (string $relation, Closure|array|string|null $callback = null, bool $useAlias = false, bool $disableExtraConditions = false, ?string $morphable = null) {
            return $this->joinRelationship($relation, $callback, 'leftJoin', $useAlias, $disableExtraConditions, morphable: $morphable);
        };
    }

    public function rightJoinRelationship(): Closure
    {
        return function (string $relation, Closure|array|string|null $callback = null, bool $useAlias = false, bool $disableExtraConditions = false, ?string $morphable = null) {
            return $this->joinRelationship($relation, $callback, 'rightJoin', $useAlias, $disableExtraConditions, morphable: $morphable);
        };
    }

    public function rightJoinRelation(): Closure
    {
        return function (string $relation, Closure|array|string|null $callback = null, bool $useAlias = false, bool $disableExtraConditions = false, ?string $morphable = null) {
            return $this->joinRelationship($relation, $callback, 'rightJoin', $useAlias, $disableExtraConditions, morphable: $morphable);
        };
    }

    /**
     * Join nested relationships.
     */
    public function joinNestedRelationship(): Closure
    {
        return function (
            string $relationships,
            Closure|array|string|null $callback = null,
            string $joinType = 'join',
            bool $useAlias = false,
            bool $disableExtraConditions = false,
            ?string $morphable = null,
        ) {
            if (!is_null($callback) && (!is_array($callback) || is_callable($callback))) {
                throw new InvalidArgumentException("Joining the nested relationship [{$relationships}] requires an array of callbacks, using the relationship names as keys.");
            }

            $joinType = JoinsHelper::$joinMethodsMap[$joinType] ?? $joinType;
            $relations = explode('.', $relationships);
            $joinHelper = JoinsHelper::prepareQuery($this);
            $callback = $joinHelper->formatJoinCallback($callback);

            // This can run inside the callback of another query, which still needs its aliases.
            $outerAliases = StaticCache::$powerJoinAliasesCache ?? new WeakMap();
            StaticCache::clear();

            try {
                $joinHelper->changeJoins($this, function () use ($relationships, $relations, $joinHelper, $callback, $joinType, $useAlias, $disableExtraConditions, $morphable) {
                    /** @var ?Model */
                    $latestModel = null;

                    $part = [];
                    foreach ($relations as $relationName) {
                        $part[] = $relationName;
                        $fullRelationName = join('.', $part);

                        $relation = $this->getRelationWithoutConstraintsProxy($relationName, $latestModel);
                        $relatedModel = $joinHelper->getRelatedModel($relation, $morphable);
                        $relationCallback = $joinHelper->getRelationshipCallback(
                            $relation,
                            $relationName,
                            $relatedModel,
                            $joinHelper->getNestedCallback($callback, $fullRelationName)
                        );
                        [$alias, $relationCallback, $onlyPivot] = $joinHelper->resolveCallback($useAlias, $relation, $relationName, $relatedModel, $relationCallback);
                        if ($onlyPivot) {
                            $joinHelper->ensureLastRelationship($relationships, $fullRelationName);
                        }

                        $useAlias = $alias ? true : $useAlias;

                        $relatedKey = $relation instanceof MorphTo ? $relatedModel::class : $relatedModel->getTable();
                        $relationKey = $latestModel ? "{$relatedKey}.{$latestModel->getTable()}.{$relationName}" : "{$relatedKey}.{$relationName}";
                        $relationJoinCache = $joinHelper->getJoinCacheKey($this, $relationKey, $alias, $onlyPivot);

                        $latestModel = $relatedModel;

                        // The next relationship joins on the related table, which is the last alias.
                        if ($relatedAlias = is_array($alias) ? end($alias) : $alias) {
                            StaticCache::setTableAliasForModel($latestModel, $relatedAlias);
                        }

                        $isNew = $joinHelper->joinRelationshipOnce($this, $relationJoinCache, fn () => $relation->performJoinForEloquentPowerJoins(
                            $this,
                            $joinType,
                            $relationCallback,
                            $alias,
                            $disableExtraConditions,
                            $morphable,
                            $onlyPivot
                        ));

                        if (!$isNew) {
                            $joinHelper->applyCallbackToJoinedRelationship($this, $relationJoinCache, $relation, $relatedModel, $relationCallback, $onlyPivot);
                        }
                    }
                });
            } finally {
                StaticCache::$powerJoinAliasesCache = $outerAliases;
            }

            return $this;
        };
    }

    /**
     * Order by a field in the defined relationship.
     */
    public function orderByPowerJoins(): Closure
    {
        return function (string|array $sort, string $direction = 'asc', ?string $aggregation = null, string $joinType = 'join', $aliases = null) {
            // The name of the function is added to the query as it is. An empty value means no aggregation.
            if ($aggregation && !preg_match('/^[a-z_]\w*(\.[a-z_]\w*)?$/iD', $aggregation)) {
                throw new InvalidArgumentException("The aggregation [{$aggregation}] is not supported. Use the name of a function, such as 'SUM'.");
            }

            // Some versions of Laravel don't escape the quotes in a JSON path on PostgreSQL. The path can have dots, so this is checked before the split.
            $sortColumn = is_array($sort) ? $sort[1] : $sort;
            if ($aggregation && Str::contains($sortColumn, '->')) {
                throw new InvalidArgumentException("The column [{$sortColumn}] is not supported. An aggregation can't sort by a JSON path.");
            }

            if (is_array($sort)) {
                $relationships = explode('.', $sort[0]);
                $column = $sort[1];
            } else {
                $relationships = explode('.', $sort);
                $column = array_pop($relationships);
            }

            $this->joinRelationship(relationName: implode('.', $relationships), callback: $aliases, joinType: $joinType);

            $join = JoinsHelper::make($this->getModel())->getLatestJoin($this);
            if ($join->onlyPivot) {
                throw new InvalidArgumentException('Sorting by the relationship ['.implode('.', $relationships).'] needs its related table, which onlyPivot() leaves out.');
            }

            $table = $join->alias ?? $join->tableName;

            if ($aggregation) {
                $grammar = $this->getQuery()->getGrammar();
                $mainTable = JoinsHelper::getMainTableOrAlias($this);

                if (is_null($this->getSelect())) {
                    $this->select(sprintf('%s.*', $mainTable));
                }

                $aliasName = sprintf(
                    '%s_%s_%s',
                    $table,
                    $column,
                    Str::replace('.', '_', $aggregation)
                );

                // Without quotes PostgreSQL returns the name in lowercase, so only the names that need quotes have them.
                $aliasName = preg_match('/^[a-z_]\w*$/i', $aliasName) ? $aliasName : $grammar->wrap($aliasName);

                $this->selectRaw(
                    sprintf(
                        '%s(%s) as %s',
                        $aggregation,
                        $grammar->wrap("{$table}.{$column}"),
                        $aliasName
                    )
                )
                    ->groupBy(sprintf('%s.%s', $mainTable, $this->getModel()->getKeyName()))
                    ->orderBy(DB::raw($aliasName), $direction);
            } else {
                if ($column instanceof Expression) {
                    $this->orderBy($column, $direction);
                } else {
                    $this->orderBy(
                        sprintf('%s.%s', $table, $column),
                        $direction
                    );
                }
            }

            return $this;
        };
    }

    public function orderByLeftPowerJoins(): Closure
    {
        return function (string|array $sort, string $direction = 'asc') {
            return $this->orderByPowerJoins(sort: $sort, direction: $direction, joinType: 'leftJoin');
        };
    }

    /**
     * Order by the COUNT aggregation using joins.
     */
    public function orderByPowerJoinsCount(): Closure
    {
        return function (string|array $sort, string $direction = 'asc') {
            return $this->orderByPowerJoins(sort: $sort, direction: $direction, aggregation: 'COUNT');
        };
    }

    public function orderByLeftPowerJoinsCount(): Closure
    {
        return function (string|array $sort, string $direction = 'asc') {
            return $this->orderByPowerJoins(sort: $sort, direction: $direction, aggregation: 'COUNT', joinType: 'leftJoin');
        };
    }

    /**
     * Order by the SUM aggregation using joins.
     */
    public function orderByPowerJoinsSum(): Closure
    {
        return function (string|array $sort, string $direction = 'asc') {
            return $this->orderByPowerJoins(sort: $sort, direction: $direction, aggregation: 'SUM');
        };
    }

    public function orderByLeftPowerJoinsSum(): Closure
    {
        return function (string|array $sort, string $direction = 'asc') {
            return $this->orderByPowerJoins(sort: $sort, direction: $direction, aggregation: 'SUM', joinType: 'leftJoin');
        };
    }

    /**
     * Order by the AVG aggregation using joins.
     */
    public function orderByPowerJoinsAvg(): Closure
    {
        return function (string|array $sort, string $direction = 'asc') {
            return $this->orderByPowerJoins(sort: $sort, direction: $direction, aggregation: 'AVG');
        };
    }

    public function orderByLeftPowerJoinsAvg(): Closure
    {
        return function (string|array $sort, string $direction = 'asc') {
            return $this->orderByPowerJoins(sort: $sort, direction: $direction, aggregation: 'AVG', joinType: 'leftJoin');
        };
    }

    /**
     * Order by the MIN aggregation using joins.
     */
    public function orderByPowerJoinsMin(): Closure
    {
        return function (string|array $sort, string $direction = 'asc') {
            return $this->orderByPowerJoins(sort: $sort, direction: $direction, aggregation: 'MIN');
        };
    }

    public function orderByLeftPowerJoinsMin(): Closure
    {
        return function (string|array $sort, string $direction = 'asc') {
            return $this->orderByPowerJoins(sort: $sort, direction: $direction, aggregation: 'MIN', joinType: 'leftJoin');
        };
    }

    /**
     * Order by the MAX aggregation using joins.
     */
    public function orderByPowerJoinsMax(): Closure
    {
        return function (string|array $sort, string $direction = 'asc') {
            return $this->orderByPowerJoins(sort: $sort, direction: $direction, aggregation: 'MAX');
        };
    }

    public function orderByLeftPowerJoinsMax(): Closure
    {
        return function (string|array $sort, string $direction = 'asc') {
            return $this->orderByPowerJoins(sort: $sort, direction: $direction, aggregation: 'MAX', joinType: 'leftJoin');
        };
    }

    /**
     * Same as Laravel 'has`, but using joins instead of where exists.
     */
    public function powerJoinHas(): Closure
    {
        return function (string $relation, string $operator = '>=', int $count = 1, $boolean = 'and', Closure|array|string|null $callback = null, ?string $morphable = null): static {
            // This has to be checked before the query changes.
            JoinsHelper::ensureValidComparison($this->getQuery(), $operator, $boolean);

            $mainTable = JoinsHelper::getMainTableOrAlias($this);

            if (is_null($this->getSelect())) {
                $defaultSelect = sprintf('%s.*', $mainTable);
                $this->getQuery()->beforeQuery(function ($queryBuilder) use ($defaultSelect) {
                    if (is_null($queryBuilder->columns) || $queryBuilder->columns === ['*']) {
                        $queryBuilder->columns = [$defaultSelect];
                    }
                });
            }

            if (is_null($this->getGroupBy())) {
                $this->groupBy(sprintf('%s.%s', $mainTable, $this->getModel()->getKeyName()));
            }

            if (Str::contains($relation, '.')) {
                $this->hasNestedUsingJoins($relation, $operator, $count, $boolean, $callback, $morphable);

                return $this;
            }

            $relationName = $relation;
            $relation = $this->getRelationWithoutConstraintsProxy($relationName);
            $joinHelper = JoinsHelper::make($this->getModel());
            $relatedModel = $joinHelper->getRelatedModel($relation, $morphable);
            $callback = $joinHelper->getRelationshipCallback($relation, $relationName, $relatedModel, $joinHelper->formatJoinCallback($callback));

            $joinHelper->joinForExistence($this, $relation, $relatedModel, $callback, $morphable);
            $relation->performHavingForEloquentPowerJoins($this, $operator, $count, $morphable, $boolean);

            return $this;
        };
    }

    public function hasNestedUsingJoins(): Closure
    {
        return function (string $relations, string $operator = '>=', int $count = 1, string $boolean = 'and', Closure|array|string|null $callback = null, ?string $morphable = null): static {
            JoinsHelper::ensureValidComparison($this->getQuery(), $operator, $boolean);

            $relationships = $relations;
            $relations = explode('.', $relations);

            $latestModel = null;
            $joinHelper = JoinsHelper::make($this->getModel());

            if (is_string($callback)) {
                throw new InvalidArgumentException("The nested relationships [{$relationships}] require an array of aliases, using the relationship names as keys.");
            }

            $callback = $joinHelper->formatJoinCallback($callback);
            $singleCallback = is_callable($callback);
            $callbackApplied = false;

            foreach ($relations as $index => $relation) {
                $relationName = $relation;

                $relation = $this->getRelationWithoutConstraintsProxy($relationName, $latestModel);

                if ($singleCallback) {
                    // A single callback is shared by all the relationships, except many to many ones, which need the array syntax.
                    $relationCallback = $relation instanceof BelongsToMany ? null : $callback;
                    $callbackApplied = $callbackApplied || $relationCallback;
                } else {
                    $relationCallback = $joinHelper->getNestedCallback($callback, implode('.', array_slice($relations, 0, $index + 1)));
                }

                $relatedModel = $joinHelper->getRelatedModel($relation, $morphable);
                $relationCallback = $joinHelper->getRelationshipCallback($relation, $relationName, $relatedModel, $relationCallback);

                if ($joinHelper->joinForExistence($this, $relation, $relatedModel, $relationCallback, $morphable)) {
                    $joinHelper->ensureLastRelationship($relationships, implode('.', array_slice($relations, 0, $index + 1)));
                }

                if (count($relations) === ($index + 1)) {
                    $relation->performHavingForEloquentPowerJoins($this, $operator, $count, $morphable, $boolean, isNested: true);
                }

                // The related table is joined last, and its model knows the alias from the callback.
                $latestModel = Arr::last($this->getQuery()->joins)->getModel();
            }

            if ($singleCallback && !$callbackApplied) {
                throw new InvalidArgumentException("The nested many to many relationships [{$relationships}] require an array of callbacks, using the relationship names as keys.");
            }

            return $this;
        };
    }

    public function powerJoinDoesntHave(): Closure
    {
        return function ($relation, $boolean = 'and', Closure|array|null $callback = null) {
            return $this->powerJoinHas($relation, '<', 1, $boolean, $callback);
        };
    }

    public function powerJoinWhereHas(): Closure
    {
        return function ($relation, $callback = null, $operator = '>=', $count = 1) {
            return $this->powerJoinHas($relation, $operator, $count, 'and', $callback);
        };
    }
}
