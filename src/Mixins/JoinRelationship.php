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
            $joinType = JoinsHelper::$joinMethodsMap[$joinType] ?? $joinType;
            $useAlias = is_string($callback) ? false : $useAlias;
            $joinHelper = JoinsHelper::make($this->getModel());
            $callback = $joinHelper->formatJoinCallback($callback);

            JoinsHelper::ensureModelIsUniqueToQuery($this);
            JoinsHelper::clearCacheBeforeQuery($this);

            if (is_null($this->getSelect())) {
                $defaultSelect = sprintf('%s.*', JoinsHelper::getMainTableOrAlias($this));
                $this->getQuery()->beforeQuery(function ($queryBuilder) use ($defaultSelect) {
                    if (is_null($queryBuilder->columns) || $queryBuilder->columns === ['*']) {
                        $queryBuilder->columns = [$defaultSelect];
                    }
                });
            }

            if (Str::contains($relationName, '.')) {
                $this->joinNestedRelationship($relationName, $callback, $joinType, $useAlias, $disableExtraConditions, $morphable);

                return $this;
            }

            $relation = $this->getRelationWithoutConstraintsProxy($relationName);
            $relatedModel = $joinHelper->getRelatedModel($relation, $morphable);
            $relationCallback = $joinHelper->getRelationshipCallback($relation, $relationName, $relatedModel, $callback);
            $alias = $joinHelper->getAliasName(
                // Joining only a morphTo relationship keeps the table name, unless the callback sets an alias.
                $useAlias && !$relation instanceof MorphTo,
                $relation,
                $relationName,
                $relatedModel,
                $relationCallback
            );

            $aliasString = is_array($alias) ? implode('.', $alias) : $alias;
            $useAlias = $alias ? true : $useAlias;

            // Different morphable classes are different joins, even if they have the same table.
            $relatedKey = $relation instanceof MorphTo ? $relatedModel::class : $relatedModel->getTable();
            if (JoinsHelper::joinsOnlyPivot($relatedModel, $relationCallback)) {
                $relatedKey = $relation->getTable();
            }

            $relationJoinCache = $alias
                ? "{$aliasString}.{$relatedKey}.{$relationName}"
                : "{$relatedKey}.{$relationName}";

            if ($joinHelper->relationshipAlreadyJoined($this->getModel(), $relationJoinCache)) {
                $joinHelper->applyCallbackToJoinedRelationship($this, $relationJoinCache, $relation, $relatedModel, $relationCallback);

                return $this;
            }

            if ($useAlias) {
                StaticCache::setTableAliasForModel($relatedModel, $alias);
            }

            $joinHelper->joinRelationshipOnce($this, $relationJoinCache, fn () => $relation->performJoinForEloquentPowerJoins(
                builder: $this,
                joinType: $joinType,
                callback: $relationCallback,
                alias: $alias,
                disableExtraConditions: $disableExtraConditions,
                morphable: $morphable,
            ));

            // Clear only the related model's alias from cache after join is performed
            if ($useAlias) {
                unset(StaticCache::$powerJoinAliasesCache[$relatedModel]);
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
            if ($callback && (!is_array($callback) || is_callable($callback))) {
                throw new InvalidArgumentException("Joining the nested relationship [{$relationships}] requires an array of callbacks, using the relationship names as keys.");
            }

            $relations = explode('.', $relationships);
            $joinHelper = JoinsHelper::make($this->getModel());
            $callback = $joinHelper->formatJoinCallback($callback);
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
                $alias = $joinHelper->getAliasName($useAlias, $relation, $relationName, $relatedModel, $relationCallback);

                $aliasString = is_array($alias) ? implode('.', $alias) : $alias;
                $useAlias = $alias ? true : $useAlias;

                $relatedKey = $relation instanceof MorphTo ? $relatedModel::class : $relatedModel->getTable();
                if (JoinsHelper::joinsOnlyPivot($relatedModel, $relationCallback)) {
                    $joinHelper->ensureLastRelationship($relationships, $fullRelationName);
                    $relatedKey = $relation->getTable();
                }

                if ($alias) {
                    $relationJoinCache = $latestModel
                        ? "{$aliasString}.{$relatedKey}.{$latestModel->getTable()}.{$relationName}"
                        : "{$aliasString}.{$relatedKey}.{$relationName}";
                } else {
                    $relationJoinCache = $latestModel
                        ? "{$relatedKey}.{$latestModel->getTable()}.{$relationName}"
                        : "{$relatedKey}.{$relationName}";
                }

                $latestModel = $relatedModel;

                // The next relationship joins on the related table, which is the last alias.
                if ($relatedAlias = is_array($alias) ? end($alias) : $alias) {
                    StaticCache::setTableAliasForModel($latestModel, $relatedAlias);
                }

                if ($joinHelper->relationshipAlreadyJoined($this->getModel(), $relationJoinCache)) {
                    $joinHelper->applyCallbackToJoinedRelationship($this, $relationJoinCache, $relation, $relatedModel, $relationCallback);

                    continue;
                }

                $joinHelper->joinRelationshipOnce($this, $relationJoinCache, fn () => $relation->performJoinForEloquentPowerJoins(
                    $this,
                    $joinType,
                    $relationCallback,
                    $alias,
                    $disableExtraConditions,
                    $morphable
                ));
            }

            StaticCache::clear();

            return $this;
        };
    }

    /**
     * Order by a field in the defined relationship.
     */
    public function orderByPowerJoins(): Closure
    {
        return function (string|array $sort, string $direction = 'asc', ?string $aggregation = null, string $joinType = 'join', $aliases = null) {
            if (is_array($sort)) {
                $relationships = explode('.', $sort[0]);
                $column = $sort[1];
                $latestRelationshipName = $relationships[count($relationships) - 1];
            } else {
                $relationships = explode('.', $sort);
                $column = array_pop($relationships);
                $latestRelationshipName = $relationships[count($relationships) - 1];
            }

            $this->joinRelationship(relationName: implode('.', $relationships), callback: $aliases, joinType: $joinType);

            $relation = null;
            foreach ($relationships as $relationshipName) {
                $relation = ($relation?->getModel() ?? $this->getModel())->$relationshipName();
            }

            $table = $relation->getModel()->getTable();
            $joinHelper = JoinsHelper::make($this->getModel());
            $callback = $joinHelper->formatJoinCallback($aliases);

            if (count($relationships) > 1) {
                $callback = $joinHelper->getNestedCallback($callback, implode('.', $relationships));
            }

            $callback = $joinHelper->getRelationshipCallback($relation, $latestRelationshipName, $relation->getModel(), $callback);
            $alias = $joinHelper->getAliasName(false, $relation, $latestRelationshipName, $relation->getModel(), $callback);
            $alias = is_array($alias) ? end($alias) : $alias;

            if (!$alias) {
                // An alias of a previous relationship also generates one for this relationship.
                $joins = collect($this->getQuery()->joins)->whereInstanceOf(PowerJoinClause::class)->where('tableName', $table);
                $alias = $joins->contains(fn (PowerJoinClause $join) => !$join->alias) ? null : $joins->last()?->alias;
            }

            $table = $alias ?? $table;

            if ($aggregation) {
                $mainTable = JoinsHelper::getMainTableOrAlias($this);

                if (is_null($this->getSelect())) {
                    $this->select(sprintf('%s.*', $mainTable));
                }

                $aliasName = sprintf(
                    '%s_%s_%s',
                    $table,
                    $column,
                    $aggregation
                );

                $this->selectRaw(
                    sprintf(
                        '%s(%s.%s) as %s',
                        $aggregation,
                        $table,
                        $column,
                        $aliasName
                    )
                )
                    ->groupBy(sprintf('%s.%s', $mainTable, $this->getModel()->getKeyName()))
                    ->orderBy(DB::raw(sprintf('%s', $aliasName)), $direction);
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

            $relation->performJoinForEloquentPowerJoins($this, 'leftPowerJoin', $callback, morphable: $morphable);
            $relation->performHavingForEloquentPowerJoins($this, $operator, $count, $boolean);

            return $this;
        };
    }

    public function hasNestedUsingJoins(): Closure
    {
        return function (string $relations, string $operator = '>=', int $count = 1, string $boolean = 'and', Closure|array|string|null $callback = null, ?string $morphable = null): static {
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
                if (JoinsHelper::joinsOnlyPivot($relatedModel, $relationCallback)) {
                    $joinHelper->ensureLastRelationship($relationships, implode('.', array_slice($relations, 0, $index + 1)));
                }

                $relation->performJoinForEloquentPowerJoins($this, 'leftPowerJoin', $relationCallback, morphable: $morphable);

                if (count($relations) === ($index + 1)) {
                    $relation->performHavingForEloquentPowerJoins($this, $operator, $count, $boolean);
                }

                // The related table is always joined last, and its model knows the alias from the callback.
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
