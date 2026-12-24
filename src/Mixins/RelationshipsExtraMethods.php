<?php

namespace Kirschbaum\PowerJoins\Mixins;

use Closure;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\Relations\HasOneOrManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOneThrough;
use Illuminate\Database\Eloquent\Relations\MorphOneOrMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Database\Eloquent\Relations\MorphToMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Kirschbaum\PowerJoins\JoinsHelper;
use Kirschbaum\PowerJoins\PowerJoinClause;
use Kirschbaum\PowerJoins\StaticCache;
use ReflectionFunction;

/**
 * @method \Illuminate\Database\Eloquent\Model getModel()
 * @method string getTable()
 * @method string getForeignPivotKeyName()
 * @method string getRelatedPivotKeyName()
 * @method bool isOneOfMany()
 * @method \Illuminate\Database\Eloquent\Builder|void getOneOfManySubQuery()
 * @method \Illuminate\Database\Eloquent\Builder getQuery()
 * @method \Illuminate\Database\Eloquent\Model getThroughParent()
 * @method string getForeignKeyName()
 * @method string getMorphType()
 * @method string getMorphClass()
 * @method string getFirstKeyName()
 * @method string getQualifiedLocalKeyName()
 * @method string getExistenceCompareKey()
 *
 * @mixin \Illuminate\Database\Eloquent\Relations\Relation
 * @mixin \Illuminate\Database\Eloquent\Relations\HasOneOrMany
 * @mixin \Illuminate\Database\Eloquent\Relations\BelongsToMany
 *
 * @property Builder $query
 * @property Model $parent
 * @property Model $throughParent
 * @property string $foreignKey
 * @property string $parentKey
 * @property string $ownerKey
 * @property string $localKey
 * @property string $secondKey
 * @property string $secondLocalKey
 * @property Model $farParent
 */
class RelationshipsExtraMethods
{
    protected function withoutPowerJoinParentConstraints()
    {
        return function () {
            // Replay Laravel's parent constraints in isolation, including their bindings.
            $base = clone $this;
            $base->query = $this->getRelated()->newModelQuery();
            $oneOfMany = method_exists($this, 'isOneOfMany') && $this->isOneOfMany();
            if ($oneOfMany) {
                $base->isOneOfMany = false;
            }
            $base->addConstraints();

            $constraints = $base->getBaseQuery();
            $count = count($constraints->wheres);
            $bindings = count($constraints->getRawBindings()['where']);
            $query = $this->getBaseQuery();

            // Local scopes can group earlier OR conditions, including the parent key.
            $leading = $query;
            while (($leading->wheres[0]['type'] ?? null) === 'Nested') {
                $leading = $leading->wheres[0]['query'];
            }
            if ($count && array_slice($leading->wheres, 0, $count) === $constraints->wheres) {
                array_splice($leading->wheres, 0, $count);
                array_splice($query->bindings['where'], 0, $bindings);
            }

            // ofMany() adds the same constraints after the aggregate's own filters.
            if ($oneOfMany && $count) {
                $aggregate = $this->getOneOfManySubQuery()->getQuery();
                if (array_slice($aggregate->wheres, -$count) === $constraints->wheres) {
                    array_splice($aggregate->wheres, -$count);
                    array_splice($aggregate->bindings['where'], count($aggregate->bindings['where']) - $bindings);
                }
            }

            return $this;
        };
    }

    /**
     * Perform the JOIN clause for eloquent power joins.
     */
    public function performJoinForEloquentPowerJoins()
    {
        return function ($builder, $joinType = 'leftJoin', $callback = null, $alias = null, bool $disableExtraConditions = false, ?string $morphable = null, bool $onlyPivot = false) {
            // A callback without a table name applies to the related table, not to the pivot table.
            if (is_callable($callback) && $this instanceof BelongsToMany) {
                $callback = [$this->getModel()->getTable() => $callback];
            }

            return match (true) {
                $this instanceof MorphToMany => $this->performJoinForEloquentPowerJoinsForMorphToMany($builder, $joinType, $callback, $alias, $disableExtraConditions, $onlyPivot),
                $this instanceof BelongsToMany => $this->performJoinForEloquentPowerJoinsForBelongsToMany($builder, $joinType, $callback, $alias, $disableExtraConditions, $onlyPivot),
                $this instanceof MorphOneOrMany => $this->performJoinForEloquentPowerJoinsForMorph($builder, $joinType, $callback, $alias, $disableExtraConditions),
                $this instanceof HasMany || $this instanceof HasOne => $this->performJoinForEloquentPowerJoinsForHasMany($builder, $joinType, $callback, $alias, $disableExtraConditions),
                $this instanceof HasManyThrough || $this instanceof HasOneThrough => $this->performJoinForEloquentPowerJoinsForHasManyThrough($builder, $joinType, $callback, $alias, $disableExtraConditions),
                $this instanceof MorphTo => $this->performJoinForEloquentPowerJoinsForMorphTo($builder, $joinType, $callback, $alias, $disableExtraConditions, $morphable),
                default => $this->performJoinForEloquentPowerJoinsForBelongsTo($builder, $joinType, $callback, $alias, $disableExtraConditions),
            };
        };
    }

    /**
     * Get the name that the query uses for the parent table of the join.
     */
    protected function getParentTableOrAlias()
    {
        return function (Builder $builder, Model $parent): string {
            // A model can be reused in many queries, so the alias of the main table comes from the query.
            return $parent === $builder->getModel()
                ? JoinsHelper::getMainTableOrAlias($builder)
                : StaticCache::getTableOrAliasForModel($parent);
        };
    }

    /**
     * Perform the JOIN clause for the BelongsTo (or similar) relationships.
     */
    protected function performJoinForEloquentPowerJoinsForBelongsTo()
    {
        return function ($query, $joinType, $callback = null, $alias = null, bool $disableExtraConditions = false) {
            $joinedTable = $this->query->getModel()->getTable();
            $parentTable = $this->getParentTableOrAlias($query, $this->parent);

            $query->{$joinType}($joinedTable, function ($join) use ($callback, $joinedTable, $parentTable, $alias, $disableExtraConditions) {
                if ($alias) {
                    $join->as($alias);
                }

                $join->on(
                    "{$parentTable}.{$this->foreignKey}",
                    '=',
                    "{$joinedTable}.{$this->ownerKey}"
                );

                if ($disableExtraConditions === false && $this->usesSoftDeletes($this->query->getScopes())) {
                    $join->whereNull("{$joinedTable}.{$this->query->getModel()->getDeletedAtColumn()}");
                }

                if ($disableExtraConditions === false) {
                    $this->applyExtraConditions($join);
                }

                if ($callback && is_callable($callback)) {
                    $join->applyCallback($callback);
                }
            }, $this->query->getModel());
        };
    }

    /**
     * Perform the JOIN clause for the BelongsToMany (or similar) relationships.
     */
    protected function performJoinForEloquentPowerJoinsForBelongsToMany()
    {
        return function ($builder, $joinType, $callback = null, $alias = null, bool $disableExtraConditions = false, bool $onlyPivot = false) {
            [$alias1, $alias2] = $alias;

            $joinedTable = $alias1 ?: $this->getTable();
            $parentTable = $this->getParentTableOrAlias($builder, $this->parent);

            $builder->{$joinType}($this->getTable(), function ($join) use ($callback, $joinedTable, $parentTable, $alias1, $onlyPivot, $disableExtraConditions, &$pivotJoin) {
                $pivotJoin = $join;
                $join->onlyPivot = $onlyPivot;

                if ($alias1) {
                    $join->as($alias1);
                }

                $join->on(
                    "{$joinedTable}.{$this->getForeignPivotKeyName()}",
                    '=',
                    "{$parentTable}.{$this->parentKey}"
                );

                if ($onlyPivot && !$disableExtraConditions) {
                    $this->ensureNoConditionsOnRelatedTable();
                    $this->applyExtraConditions($join);
                }

                if (is_array($callback) && isset($callback[$this->getTable()])) {
                    $join->applyCallback($callback[$this->getTable()]);
                }
            });

            if ($onlyPivot) {
                return $this;
            }

            $builder->{$joinType}($this->getModel()->getTable(), function ($join) use ($callback, $joinedTable, $alias2, $disableExtraConditions, &$pivotJoin) {
                $joinedTable = $pivotJoin->alias ?? $joinedTable;
                $join->onlyPivot = false;

                if ($alias2) {
                    $join->as($alias2);
                }

                $join->on(
                    "{$this->getModel()->getTable()}.{$this->getRelatedKeyName()}",
                    '=',
                    "{$joinedTable}.{$this->getRelatedPivotKeyName()}"
                );

                if ($disableExtraConditions === false && $this->usesSoftDeletes($this->query->getScopes())) {
                    $join->whereNull($this->query->getModel()->getQualifiedDeletedAtColumn());
                }

                // applying any extra conditions to the belongs to many relationship
                if ($disableExtraConditions === false) {
                    $this->applyExtraConditions($join, $pivotJoin);
                }

                if (is_array($callback) && isset($callback[$this->getModel()->getTable()])) {
                    $join->applyCallback($callback[$this->getModel()->getTable()]);
                }
            }, $this->getModel());

            return $this;
        };
    }

    /**
     * Perform the JOIN clause for the MorphToMany (or similar) relationships.
     */
    protected function performJoinForEloquentPowerJoinsForMorphToMany()
    {
        return function ($builder, $joinType, $callback = null, $alias = null, bool $disableExtraConditions = false, bool $onlyPivot = false) {
            [$alias1, $alias2] = $alias;

            $joinedTable = $alias1 ?: $this->getTable();
            $parentTable = $this->getParentTableOrAlias($builder, $this->parent);
            $onPivot = !$disableExtraConditions && $this->hasConditionsOnlyOnTable($this->getTable());

            if ($onlyPivot && !$disableExtraConditions) {
                $this->ensureNoConditionsOnRelatedTable();
            }

            $builder->{$joinType}($this->getTable(), function ($join) use ($callback, $joinedTable, $parentTable, $alias1, $onPivot, $onlyPivot, &$pivotJoin) {
                $pivotJoin = $join;
                $join->onlyPivot = $onlyPivot;

                if ($alias1) {
                    $join->as($alias1);
                }

                $join->on(
                    "{$joinedTable}.{$this->getForeignPivotKeyName()}",
                    '=',
                    "{$parentTable}.{$this->parentKey}"
                )->where("{$joinedTable}.{$this->getMorphType()}", '=', $this->getMorphClass());

                if ($onPivot) {
                    $this->applyExtraConditions($join);
                }

                if (is_array($callback) && isset($callback[$this->getTable()])) {
                    $join->applyCallback($callback[$this->getTable()]);
                }
            });

            if ($onlyPivot) {
                return $this;
            }

            $builder->{$joinType}($this->getModel()->getTable(), function ($join) use ($callback, $joinedTable, $alias2, $disableExtraConditions, $onPivot, &$pivotJoin) {
                $joinedTable = $pivotJoin->alias ?? $joinedTable;
                $join->onlyPivot = false;

                if ($alias2) {
                    $join->as($alias2);
                }

                $join->on(
                    $this->getQualifiedRelatedKeyName(),
                    '=',
                    "{$joinedTable}.{$this->getRelatedPivotKeyName()}"
                );

                if ($disableExtraConditions === false && $this->usesSoftDeletes($this->query->getScopes())) {
                    $join->whereNull($this->query->getModel()->getQualifiedDeletedAtColumn());
                }

                if (!$disableExtraConditions && !$onPivot) {
                    $this->applyExtraConditions($join, $pivotJoin);
                }

                if (is_array($callback) && isset($callback[$this->getModel()->getTable()])) {
                    $join->applyCallback($callback[$this->getModel()->getTable()]);
                }
            }, $this->getModel());

            return $this;
        };
    }

    /**
     * Perform the JOIN clause for the Morph (or similar) relationships.
     */
    protected function performJoinForEloquentPowerJoinsForMorph()
    {
        return function ($builder, $joinType, $callback = null, $alias = null, bool $disableExtraConditions = false) {
            $parentTable = $this->getParentTableOrAlias($builder, $this->parent);

            $builder->{$joinType}($this->getModel()->getTable(), function ($join) use ($callback, $disableExtraConditions, $alias, $parentTable) {
                if ($alias) {
                    $join->as($alias);
                }

                $join->on(
                    "{$this->getModel()->getTable()}.{$this->getForeignKeyName()}",
                    '=',
                    "{$parentTable}.{$this->localKey}"
                )->where("{$this->getModel()->getTable()}.{$this->getMorphType()}", '=', $this->getMorphClass());

                if ($disableExtraConditions === false && $this->usesSoftDeletes($this->query->getScopes())) {
                    $join->whereNull($this->query->getModel()->getQualifiedDeletedAtColumn());
                }

                if ($disableExtraConditions === false) {
                    $this->applyExtraConditions($join);
                }

                $this->applyOneOfManyCondition($join, $callback, $disableExtraConditions);
            }, $this->getModel());

            return $this;
        };
    }

    /**
     * Perform the JOIN clause for when calling the morphTo method from the morphable class.
     */
    protected function performJoinForEloquentPowerJoinsForMorphTo()
    {
        return function ($builder, $joinType, $callback = null, $alias = null, bool $disableExtraConditions = false, ?string $morphable = null) {
            /** @var Model */
            $modelInstance = new $morphable();

            $parentTable = $this->getParentTableOrAlias($builder, $this->parent);

            $builder->{$joinType}($modelInstance->getTable(), function ($join) use ($modelInstance, $callback, $alias, $parentTable, $disableExtraConditions) {
                if ($alias) {
                    $join->as($alias);
                }

                $join->on(
                    "{$parentTable}.{$this->getForeignKeyName()}",
                    '=',
                    "{$modelInstance->getTable()}.{$modelInstance->getKeyName()}"
                )->where("{$parentTable}.{$this->getMorphType()}", '=', $modelInstance->getMorphClass());

                if ($disableExtraConditions === false && $this->usesSoftDeletes($modelInstance->getScopes())) {
                    $join->whereNull($modelInstance->getQualifiedDeletedAtColumn());
                }

                if ($disableExtraConditions === false) {
                    $this->applyExtraConditions($join);
                }

                if ($callback && is_callable($callback)) {
                    $join->applyCallback($callback);
                }
            }, $modelInstance);

            return $this;
        };
    }

    /**
     * Perform the JOIN clause for the HasMany (or similar) relationships.
     */
    protected function performJoinForEloquentPowerJoinsForHasMany()
    {
        return function ($builder, $joinType, $callback = null, $alias = null, bool $disableExtraConditions = false) {
            $joinedTable = $alias ?: $this->query->getModel()->getTable();
            $parentTable = $this->getParentTableOrAlias($builder, $this->parent);

            $builder->{$joinType}($this->query->getModel()->getTable(), function ($join) use ($callback, $joinedTable, $parentTable, $alias, $disableExtraConditions) {
                if ($alias) {
                    $join->as($alias);
                }

                $join->on(
                    "{$joinedTable}.{$this->getForeignKeyName()}",
                    '=',
                    "{$parentTable}.{$this->localKey}"
                );

                if ($disableExtraConditions === false && $this->usesSoftDeletes($this->query->getScopes())) {
                    $join->whereNull(
                        "{$joinedTable}.{$this->query->getModel()->getDeletedAtColumn()}"
                    );
                }

                if ($disableExtraConditions === false) {
                    $this->applyExtraConditions($join);
                }

                $this->applyOneOfManyCondition($join, $callback, $disableExtraConditions);
            }, $this->query->getModel());
        };
    }

    /**
     * Apply the callback without letting an OR bypass the one-of-many selection.
     */
    protected function applyOneOfManyCondition()
    {
        return function (PowerJoinClause $join, $callback, bool $disableExtraConditions) {
            $oneOfMany = method_exists($this, 'isOneOfMany') && $this->isOneOfMany();
            if (is_callable($callback)) {
                $join->applyCallback($callback, keepLeadingOr: !$oneOfMany);
            }

            if (!$oneOfMany) {
                return;
            }

            if ($disableExtraConditions && $this->usesSoftDeletes($this->getRelated())) {
                $this->includeTrashedInAggregates($this->query);
            }

            // Laravel joins the aggregates of ofMany() the same way in whereHas().
            $model = $this->getRelated();
            $query = $model->newModelQuery();
            $this->mergeOneOfManyJoinsTo($query);

            // Right joins preserve non-matching rows, so select the winners before joining.
            if ($join->type === 'right') {
                if ($this instanceof MorphOneOrMany) {
                    $query->where($this->getQualifiedMorphType(), $this->getMorphClass());
                }

                $join->fromSub($query->select($model->qualifyColumn('*')), $join->alias ?? $model->getTable());
                $join->table = $join->from;

                return;
            }

            $join->whereIn($join->qualifyColumn($model->getKeyName()), $query->select($model->getQualifiedKeyName()));
        };
    }

    protected function includeTrashedInAggregates()
    {
        return function (Builder $query) {
            // Laravel exposes only the first aggregate. Each tie-breaker lives in a deferred join.
            foreach ($query->getQuery()->beforeQueryCallbacks as $callback) {
                if (!$callback instanceof Closure) {
                    continue;
                }

                $reflection = new ReflectionFunction($callback);
                $subQuery = $reflection->getClosureUsedVariables()['subQuery'] ?? null;
                if ($reflection->getClosureThis() === $this && $subQuery instanceof Builder) {
                    $subQuery->withoutGlobalScope(SoftDeletingScope::class);
                    $this->includeTrashedInAggregates($subQuery);
                }
            }
        };
    }

    /**
     * Perform the JOIN clause for the HasManyThrough relationships.
     */
    protected function performJoinForEloquentPowerJoinsForHasManyThrough()
    {
        return function ($builder, $joinType, $callback = null, $alias = null, bool $disableExtraConditions = false) {
            [$alias1, $alias2] = $alias;
            $throughTable = $alias1 ?: $this->getThroughParent()->getTable();
            $farTable = $alias2 ?: $this->getModel()->getTable();
            $farParentTable = $this->getParentTableOrAlias($builder, $this->getFarParent());

            // The conditions stay on the intermediate table, unless they need the far table too.
            $onThroughTable = $this->hasConditionsOnlyOnTable($this->getThroughParent()->getTable());

            $builder->{$joinType}($this->getThroughParent()->getTable(), function (PowerJoinClause $join) use ($callback, $throughTable, $farParentTable, $alias1, $disableExtraConditions, $onThroughTable, &$throughJoin) {
                $throughJoin = $join;

                if ($alias1) {
                    $join->as($alias1);
                }

                $join->on(
                    "{$throughTable}.{$this->getFirstKeyName()}",
                    '=',
                    "{$farParentTable}.{$this->localKey}"
                );

                if ($disableExtraConditions === false && $this->usesSoftDeletes($this->getThroughParent())) {
                    $join->whereNull($this->getThroughParent()->getQualifiedDeletedAtColumn());
                }

                if ($disableExtraConditions === false && $onThroughTable) {
                    $this->applyExtraConditions($join);
                }

                if (is_array($callback) && isset($callback[$this->getThroughParent()->getTable()])) {
                    $join->applyCallback($callback[$this->getThroughParent()->getTable()]);
                }

                if ($callback && is_callable($callback)) {
                    $join->applyCallback($callback);
                }
            }, $this->getThroughParent());

            $builder->{$joinType}($this->getModel()->getTable(), function (PowerJoinClause $join) use ($callback, $throughTable, $farTable, $alias2, $disableExtraConditions, $onThroughTable, &$throughJoin) {
                $throughTable = $throughJoin->alias ?? $throughTable;

                if ($alias2) {
                    $join->as($alias2);
                }

                $join->on(
                    "{$farTable}.{$this->secondKey}",
                    '=',
                    "{$throughTable}.{$this->secondLocalKey}"
                );

                if (!$disableExtraConditions && $this->usesSoftDeletes($this->getScopes())) {
                    $join->whereNull("{$farTable}.{$this->getModel()->getDeletedAtColumn()}");
                }

                if ($disableExtraConditions === false && !$onThroughTable) {
                    $this->applyExtraConditions($join, $throughJoin);
                }

                if (is_array($callback) && isset($callback[$this->getModel()->getTable()])) {
                    $join->applyCallback($callback[$this->getModel()->getTable()]);
                }
            }, $this->getModel());

            return $this;
        };
    }

    /**
     * Perform the "HAVING" clause for eloquent power joins.
     */
    public function performHavingForEloquentPowerJoins()
    {
        return function ($builder, $operator, $count, ?string $morphable = null, string $boolean = 'and', bool $isNested = false) {
            JoinsHelper::ensureValidComparison($builder, $operator, $boolean);

            if (is_null($builder->getSelect())) {
                $builder->select(sprintf('%s.*', JoinsHelper::getMainTableOrAlias($builder)));
            }

            $model = JoinsHelper::make($this->getModel())->getRelatedModel($this, $morphable);

            // The last join can be the related table, or the pivot table with onlyPivot(). Its alias can be different from the table name.
            // A callback can change the table of the model, so the same model is the related table too.
            // Without a power join of the related table, the key has the table name of the model and all the rows are counted.
            $query = JoinsHelper::getBaseQuery($builder);
            $join = Arr::last($query->joins ?? []);
            $isRelatedPowerJoin = $join instanceof PowerJoinClause && ($join->onlyPivot
                ? $this instanceof BelongsToMany && $join->tableName === $this->getTable()
                : $join->getModel() === $model || $join->tableName === (string) $model->getTable());
            $key = $query->getGrammar()->wrap($isRelatedPowerJoin
                ? ($join->alias ?? $join->tableName).'.'.($join->onlyPivot ? $this->getRelatedPivotKeyName() : $model->getKeyName())
                : $model->getQualifiedKeyName());

            // Other joins repeat the related rows, so they are counted with distinct. An existence check doesn't need that,
            // and is faster without it. A pivot table, an intermediate table or a join in the callback can repeat a related
            // row too, and has() counts each of those. A nested relationship counts the rows of all the parents.
            $isExistenceCheck = in_array($operator, ['>=', '<'], true) && $count === 1;
            $canRepeatRows = !$isRelatedPowerJoin || $isNested || $this instanceof BelongsToMany || $this instanceof HasOneOrManyThrough || !empty($join->joins);
            $countSql = sprintf($isExistenceCheck || $canRepeatRows ? 'count(%s)' : 'count(distinct %s)', $key);

            $builder
                ->selectRaw(sprintf('%s as %s_count', $countSql, Str::replace('.', '_', $model->getTable())))
                ->havingRaw(sprintf('%s %s %d', $countSql, $operator, $count), [], $boolean);
        };
    }

    /**
     * Checks if the relationship model uses soft deletes.
     */
    public function usesSoftDeletes()
    {
        /*
         * @param \Illuminate\Database\Eloquent\Model|array $model
         */
        return function ($model) {
            if ($model instanceof Model) {
                return in_array(SoftDeletes::class, class_uses_recursive($model), true);
            }

            return array_key_exists(SoftDeletingScope::class, $model);
        };
    }

    /**
     * Get the throughParent for the HasManyThrough relationship.
     */
    public function getThroughParent()
    {
        return function () {
            return $this->throughParent;
        };
    }

    /**
     * Get the farParent for the HasManyThrough relationship.
     */
    public function getFarParent()
    {
        return function () {
            return $this->farParent;
        };
    }

    /**
     * Apply the conditions of the relationship definition to the join.
     */
    public function applyExtraConditions()
    {
        return function (PowerJoinClause $join, ?PowerJoinClause $intermediateJoin = null) {
            $query = $this->getQuery()->getQuery();
            $bindings = $query->getRawBindings()['where'];

            // Keep the original table in scope for opaque expressions such as counted whereHas().
            if ($join->alias && !$intermediateJoin && $join->getModel() && $this->hasRawConditions($query->wheres)) {
                $model = $join->getModel();
                $matching = $model->newModelQuery()->select($model->getQualifiedKeyName());
                $matching->getQuery()->mergeWheres($query->wheres, $bindings);
                $join->whereIn($join->qualifyColumn($model->getKeyName()), $matching);

                return;
            }

            // A column without a table can also belong to the pivot or the intermediate table.
            $unqualified = !$intermediateJoin || ($join->alias && $this instanceof BelongsToMany);

            $wheres = array_map(function (array $where) use ($join, $intermediateJoin, $unqualified) {
                $where = $join->qualifyCondition($where, $unqualified);

                return $intermediateJoin?->qualifyCondition($where, unqualified: false) ?? $where;
            }, $query->wheres);

            if (collect($wheres)->contains(fn ($where) => str_starts_with($where['boolean'], 'or'))) {
                $join->where(fn ($group) => $group->mergeWheres($wheres, $bindings));
            } else {
                $join->mergeWheres($wheres, $bindings);
            }
        };
    }

    /**
     * The conditions of the relationship definition can't use the table that onlyPivot() leaves out.
     */
    protected function ensureNoConditionsOnRelatedTable()
    {
        return function (): void {
            if (!$this->hasConditionsOnlyOnTable($this->getTable())) {
                throw new InvalidArgumentException("The relationship [{$this->getRelationName()}] can't use onlyPivot(), because it has conditions on the related table.");
            }
        };
    }

    protected function hasRawConditions()
    {
        return function (array $wheres): bool {
            return collect($wheres)->contains(function (array $where) {
                if ($where['type'] === 'Nested') {
                    return $this->hasRawConditions($where['query']->wheres);
                }

                return $where['type'] === 'raw'
                    || ($where['column'] ?? null) instanceof Expression
                    || ($where['value'] ?? null) instanceof Expression
                    || (isset($where['values']) && collect($where['values'])->contains(fn ($value) => $value instanceof Expression));
            });
        };
    }

    /**
     * Leave unqualified columns until both tables are in scope.
     */
    public function hasConditionsOnlyOnTable()
    {
        return function (string $table, ?array $wheres = null): bool {
            return collect($wheres ?? $this->getQuery()->getQuery()->wheres)->every(function (array $where) use ($table) {
                if ($where['type'] === 'Nested') {
                    return $this->hasConditionsOnlyOnTable($table, $where['query']->wheres);
                }

                return !isset($where['query'])
                    && $where['type'] !== 'betweenColumns'
                    && is_string($where['column'] ?? null)
                    && Str::startsWith($where['column'], "{$table}.")
                    && !$this->hasRawConditions([$where]);
            });
        };
    }
}
