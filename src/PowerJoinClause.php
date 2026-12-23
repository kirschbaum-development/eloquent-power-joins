<?php

namespace Kirschbaum\PowerJoins;

use Closure;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\PostgresGrammar;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use InvalidArgumentException;
use ReflectionClass;

class PowerJoinClause extends JoinClause
{
    /**
     * @var Model
     */
    public $model;

    /**
     * Table name backup in case an alias is being used.
     *
     * @var string
     */
    public $tableName;

    /**
     * Alias name.
     */
    public ?string $alias = null;

    /**
     * Joined table alias name (mostly for belongs to many aliases).
     */
    public ?string $joinedTableAlias = null;

    /**
     * Whether the query already uses the table name, so it can mean another table than the joined one.
     */
    protected bool $tableIsAmbiguous;

    /**
     * The conditions that already use the alias while a callback runs.
     */
    protected array $conditionsWithAlias = [];

    /**
     * The conditions that were there before the running callback or local scope.
     */
    protected array $conditionsBefore = [];

    /**
     * Whether the running callback asked for the global scopes, or null without a callback.
     */
    protected ?bool $addGlobalScopes = null;

    /**
     * Whether the callback asked to join only the pivot table, or null when the relationship is not many to many.
     */
    public ?bool $onlyPivot = null;

    /**
     * Create a new join clause instance.
     */
    public function __construct(Builder $parentQuery, $type, string $table, ?Model $model = null)
    {
        parent::__construct($parentQuery, $type, $table);

        $this->model = $model;
        $this->tableName = $table;
        $this->refreshTableAmbiguity($parentQuery);
    }

    /**
     * Update whether the query already uses the table name. The query can't have this join or later ones.
     */
    public function refreshTableAmbiguity(Builder $parentQuery): void
    {
        $this->tableIsAmbiguous = $this->queryUsesTable($parentQuery, $this->tableName, includeUnclear: true);
    }

    /**
     * Run the callback of the join, make its conditions use the alias, and group them if they have an OR.
     *
     * @param bool $keepLeadingOr Whether a callback that starts with an OR is an alternative to the existing conditions
     * @param ?int $joinsBeforeScopes Number of joins before the first global scope ran, or null for an ordinary callback
     */
    public function applyCallback(callable $callback, bool $keepLeadingOr = true, ?int $joinsBeforeScopes = null): self
    {
        $original = $this->wheres;
        $this->conditionsBefore = $original;
        $this->conditionsWithAlias = $this->alias ? $original : [];
        $this->addGlobalScopes = false;

        try {
            $callback($this);
        } finally {
            $addGlobalScopes = $this->addGlobalScopes;
            $this->addGlobalScopes = null;
            $this->conditionsBefore = [];
            $this->conditionsWithAlias = [];
        }

        $added = array_diff_key($this->wheres, $original);

        if ($this->alias) {
            // The callback can join the table again. A global scope is written for the model, so there the table name
            // means the joined table, unless a scope joins another table with that name.
            $queryHasTable = $this->tableIsAmbiguous || $this->joinsUseTable($this->joins ?? [], $this->tableName, includeUnclear: true);
            $tableIsAmbiguous = is_null($joinsBeforeScopes)
                ? $queryHasTable
                : $this->joinsUseTable(array_slice($this->joins ?? [], $joinsBeforeScopes), $this->tableName, includeUnclear: true);
            $added = array_map(fn (array $where) => $this->useAliasInCallbackCondition($where, $tableIsAmbiguous, $queryHasTable), $added);
            $this->wheres = array_replace($this->wheres, $added);
        }

        $isOr = fn (array $where) => Str::startsWith($where['boolean'], 'or');

        // Like in whereHas(), a callback that starts with an OR is an alternative to the existing conditions.
        if (collect($added)->skip($keepLeadingOr ? 1 : 0)->contains($isOr)) {
            $this->wheres = array_intersect_key($this->wheres, $original);
            $this->where(
                // The bindings are already in the join, in the same order.
                fn ($group) => $group->mergeWheres($added, []),
                boolean: $keepLeadingOr && $isOr(reset($added)) ? 'or' : 'and'
            );
        }

        return $addGlobalScopes ? $this->groupOrConditions()->withGlobalScopes() : $this;
    }

    /**
     * Put the existing conditions inside parentheses, so the next ones apply to all the alternatives.
     */
    public function groupOrConditions(): self
    {
        if (collect($this->wheres)->skip(1)->contains(fn (array $where) => Str::startsWith($where['boolean'], 'or'))) {
            $wheres = $this->wheres;
            $this->wheres = [];
            $this->where(fn ($group) => $group->mergeWheres($wheres, []));
            $this->wheres[0]['isImplicitGroup'] = true;
        }

        return $this;
    }

    /**
     * Run the given local scopes. In Eloquent, this would group the conditions of the relationship too.
     *
     * The Eloquent builder is kept between the calls, because the next scope can require one.
     */
    public function scopes(array|string $scopes): mixed
    {
        if (!$this->getModel()) {
            return $this;
        }

        $builder = $this->getModel()->newEloquentBuilder($this)->setModel($this->getModel());

        foreach (Arr::wrap($scopes) as $scope => $parameters) {
            // A scope without parameters is given by its name only.
            [$scope, $parameters] = is_int($scope) ? [$parameters, []] : [$scope, Arr::wrap($parameters)];

            $builder = $this->callLocalScope(fn () => $this->getModel()->callNamedScope($scope, [$builder, ...$parameters]) ?? $builder);
        }

        return $builder;
    }

    /**
     * Run a local scope. Like in Eloquent, when the scope adds conditions, its own conditions and the ones of the
     * callback before it are grouped if they have an OR.
     */
    private function callLocalScope(callable $scope): mixed
    {
        $conditionsBefore = $this->conditionsBefore;
        $this->conditionsBefore = $existing = $this->wheres;

        try {
            $result = $scope() ?? $this;
        } finally {
            $this->conditionsBefore = $conditionsBefore;
        }

        if ($added = array_diff_key($this->wheres, $existing)) {
            $existing = array_intersect_key($this->wheres, $existing);
            // Like in Eloquent, withTrashed() and onlyTrashed() don't change the conditions of a scope.
            $added = array_map(fn (array $where) => ['isFromScope' => true] + $where, $added);

            // The keys are kept, so an outer scope still knows its own conditions.
            $this->wheres = array_intersect_key($existing, $conditionsBefore)
                + $this->groupIfOr(array_diff_key($existing, $conditionsBefore))
                + $this->groupIfOr($added);
        }

        return $result;
    }

    /**
     * Put the conditions inside parentheses, if there is an OR after the first one.
     */
    private function groupIfOr(array $wheres): array
    {
        $first = array_key_first($wheres);

        foreach ($wheres as $index => $where) {
            if ($index !== $first && Str::startsWith($where['boolean'], 'or')) {
                $group = $this->newQuery();
                $group->wheres = $wheres;

                // The group has the index of its first condition, so it stays distinct from the existing ones.
                return [$first => [
                    'type' => 'Nested',
                    'query' => $group,
                    'boolean' => Str::startsWith($wheres[$first]['boolean'], 'or') ? 'or' : 'and',
                    'isImplicitGroup' => true,
                ]];
            }
        }

        return $wheres;
    }

    /**
     * Whether the query has a table or an alias with the name.
     *
     * @param bool $includeUnclear Whether a possible use counts too: the name in raw SQL without a clear alias, or without its schema
     */
    private function queryUsesTable(Builder $query, string $name, bool $includeUnclear): bool
    {
        if ($this->joinsUseTable($query->joins ?? [], $name, $includeUnclear)) {
            return true;
        }

        $table = $query instanceof JoinClause ? $query->table : $query->from;
        $nameWithoutSchema = Str::afterLast($name, '.');

        if ($table instanceof Expression) {
            // Raw SQL already has the table prefix, and can quote the schema and the table separately.
            $prefix = $query->getConnection()->getTablePrefix();
            $sql = (string) $table->getValue($query->getGrammar());

            // Long SQL is slow to parse.
            if (stripos($sql, $nameWithoutSchema) === false) {
                return false;
            }

            // On SQLite, the tables of a join in parentheses can be used outside them.
            $isJoin = preg_match('/^\s*\((?!\s*(?:select|with|values)\b)/i', $sql);
            $alias = $isJoin ? null : JoinsHelper::getRawTableAlias($sql);

            if (is_null($alias)) {
                return $includeUnclear && preg_match('/(?<!\w)'.preg_quote($prefix.$nameWithoutSchema, '/').'(?!\w)/i', $sql);
            }

            // Only the alias can be used outside the raw table.
            return strcasecmp($alias, $prefix.$name) === 0
                || ($includeUnclear && strcasecmp($alias, $prefix.$nameWithoutSchema) === 0);
        }

        // A table with an alias can't be used by its own name.
        return preg_match('/(?:^|[\s.])'.preg_quote($name, '/').'\s*$/i', (string) $table)
            || ($includeUnclear && preg_match('/(?:^|\s)'.preg_quote($nameWithoutSchema, '/').'\s*$/i', (string) $table));
    }

    private function joinsUseTable(array $joins, string $name, bool $includeUnclear): bool
    {
        foreach ($joins as $join) {
            if ($this->queryUsesTable($join, $name, $includeUnclear)) {
                return true;
            }
        }

        return false;
    }

    protected function useAliasInCallbackCondition(array $where, bool $tableIsAmbiguous, bool $queryHasTable): array
    {
        if ($where['type'] === 'Nested') {
            $where['query'] = $where['query']->clone();
            $where['query']->wheres = array_map(
                fn (array $condition) => $this->useAliasInCallbackCondition($condition, $tableIsAmbiguous, $queryHasTable),
                $where['query']->wheres
            );

            return $where;
        }

        // Comparisons and subqueries can refer to the other table with the same name.
        if ($tableIsAmbiguous && ($where['type'] === 'Column' || isset($where['query']))) {
            return $where;
        }

        if ($queryHasTable && isset($where['query'])) {
            $where['query'] = $this->convertUnions($where['query']);

            // Compiled SQL keeps the table name. When that is another table, the whole subquery keeps it too, because
            // the subquery would compare two different rows.
            if ($this->hasCompiledReference($where['query'])) {
                return $where;
            }
        }

        return $this->qualifyCondition($where, unqualified: false, isCallback: true);
    }

    /**
     * Convert the Eloquent builders and relationships in all unions of a subquery to query builders.
     *
     * Each conversion runs their global scopes, so this is done once, before the subquery is checked and compiled.
     */
    private function convertUnions(Builder $query): Builder
    {
        $query = $query->clone();

        foreach ($query->unions ?? [] as $index => ['query' => $union]) {
            $query->unions[$index]['query'] = $this->convertUnions($union instanceof Builder ? $union : $union->toBase());
        }

        foreach (['wheres', 'havings'] as $conditions) {
            foreach ($query->{$conditions} ?? [] as $index => $condition) {
                if (isset($condition['query'])) {
                    $query->{$conditions}[$index]['query'] = $this->convertUnions($condition['query']);
                }
            }
        }

        foreach ($query->joins ?? [] as $index => $join) {
            $query->joins[$index] = $this->convertUnions($join);
        }

        return $query;
    }

    /**
     * Whether a subquery can refer to the joined table in SQL that is already compiled, such as in whereIn() or fromSub().
     *
     * It can't tell a reference to the joined table from one to a table inside the compiled SQL, so both count.
     */
    private function hasCompiledReference(Builder $query): bool
    {
        // The joins of a query are part of it, so they don't have to be checked again for its own tables.
        if (!$query instanceof JoinClause) {
            if ($this->partHasCompiledReference(array_column($query->unions ?? [], 'query'), $query)) {
                return true;
            }

            if ($this->subqueryHasOwnTable($query, includeUnclear: true)) {
                return false;
            }
        }

        return $this->partHasCompiledReference([
            $query instanceof JoinClause ? $query->table : $query->from,
            $query->joins,
            // Other databases ignore the columns of distinct().
            $query->getGrammar() instanceof PostgresGrammar ? $query->distinct : null,
            $query->columns,
            $query->wheres,
            $query->groups,
            $query->havings,
            $query->orders,
        ], $query);
    }

    private function partHasCompiledReference(mixed $part, Builder $query): bool
    {
        if ($part instanceof Builder) {
            return $this->hasCompiledReference($part);
        }

        $sql = match (true) {
            $part instanceof Expression => (string) $part->getValue($query->getGrammar()),
            // Raw conditions and orders.
            is_array($part) && is_string($part['sql'] ?? null) => $part['sql'],
            default => null,
        };

        if (!is_null($sql)) {
            $prefix = preg_quote($query->getConnection()->getTablePrefix(), '/');
            $table = preg_quote(Str::afterLast($this->tableName, '.'), '/');

            return (bool) preg_match("/(?<!\\w)(?:{$prefix})?{$table}[\"`\\]]?\\s*\\./i", $sql);
        }

        foreach (is_array($part) ? $part : [] as $value) {
            if (!is_scalar($value) && $this->partHasCompiledReference($value, $query)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the table name in a subquery means a table of the subquery, or the alias would mean one.
     */
    private function subqueryHasOwnTable(Builder $query, bool $includeUnclear): bool
    {
        return $this->queryUsesTable($query, $this->tableName, $includeUnclear)
            || $this->queryUsesTable($query, $this->alias, includeUnclear: false);
    }

    /**
     * Add an alias to the table being joined.
     */
    public function as(string $alias, ?string $joinedTableAlias = null): self
    {
        // A callback can set the same alias again, and the table can be a subquery that already has it.
        if ($this->alias !== $alias) {
            $this->table = sprintf('%s as %s', $this->table, $alias);
        }

        $this->alias = $alias;
        $this->joinedTableAlias = $joinedTableAlias;
        $this->useTableAliasInConditions();

        if ($this->model) {
            StaticCache::setTableAliasForModel($this->model, $alias);
        }

        return $this;
    }

    public function on($first, $operator = null, $second = null, $boolean = 'and'): self
    {
        parent::on($first, $operator, $second, $boolean);
        $this->useTableAliasInConditions();

        return $this;
    }

    public function getModel()
    {
        return $this->model;
    }

    /**
     * Apply the global scopes to the joined query. In a callback they are added at the end, so an OR can't bypass them.
     */
    public function withGlobalScopes(): self
    {
        if (!$this->model) {
            return $this;
        }

        if (!is_null($this->addGlobalScopes)) {
            $this->addGlobalScopes = true;

            return $this;
        }

        // Later scopes can refer to the tables that earlier scopes joined.
        $joinsBeforeScopes = count($this->joins ?? []);

        foreach ($this->model->getGlobalScopes() as $scope) {
            if ($scope instanceof SoftDeletingScope) {
                continue;
            }

            $this->applyCallback(
                fn () => $scope instanceof Closure ? $scope->call($this, $this) : (new $scope())->apply($this, $this->model),
                keepLeadingOr: false,
                joinsBeforeScopes: $joinsBeforeScopes
            );
        }

        return $this;
    }

    /**
     * Apply the table alias in the existing join conditions.
     */
    protected function useTableAliasInConditions(): self
    {
        if (!$this->alias) {
            return $this;
        }

        foreach (array_diff_key($this->wheres, $this->conditionsWithAlias) as $index => $where) {
            if ($where['type'] === 'Column') {
                $this->wheres[$index] = $this->useAliasInWhereColumnType($where);
            } elseif (isset($where['column'])) {
                $this->wheres[$index]['column'] = $this->replaceTableWithAlias($where['column']);
            } elseif (isset($where['isImplicitGroup'])) {
                $this->wheres[$index]['query'] = $where['query']->clone();
                $this->wheres[$index]['query']->alias = $this->alias;
                $this->wheres[$index]['query']->useTableAliasInConditions();
            }
        }

        return $this;
    }

    /**
     * Qualify the columns of a condition by the alias or the table of the joined model, raw SQL is kept as it is.
     *
     * When a subquery has the table name in raw SQL without a clear alias, it is not clear which table a column belongs
     * to. Then the conditions of a relationship use the alias, and the conditions of a callback keep the name they
     * were given.
     */
    public function qualifyCondition(array $where, bool $unqualified = true, bool $isCallback = false): array
    {
        $qualify = function (mixed $column) use ($unqualified): mixed {
            $column = $this->alias ? $this->replaceTableWithAlias($column) : $column;

            return $unqualified && is_string($column) ? $this->qualifyColumn($column) : $column;
        };

        foreach (array_intersect_key($where, ['column' => 1, 'first' => 1, 'second' => 1]) as $key => $column) {
            $where[$key] = $qualify($column);
        }

        if (isset($where['columns'])) {
            $where['columns'] = array_map($qualify, $where['columns']);
        }

        if ($where['type'] === 'betweenColumns') {
            $where['values'] = array_map($qualify, $where['values']);
        }

        if ($where['type'] === 'Nested') {
            $where['query'] = $where['query']->clone();
            foreach (['wheres', 'havings'] as $conditions) {
                $where['query']->{$conditions} = $this->qualifyConditions($where['query']->{$conditions}, $unqualified, $isCallback);
            }
        } elseif (isset($where['query'])) {
            $where['query'] = $this->qualifySubquery($where['query'], $isCallback);
        }

        return $where;
    }

    private function qualifyConditions(?array $conditions, bool $unqualified, bool $isCallback): ?array
    {
        return is_null($conditions)
            ? null
            : array_map(fn (array $condition) => $this->qualifyCondition($condition, $unqualified, $isCallback), $conditions);
    }

    /**
     * Use the alias in every part of a subquery that can refer to the joined table, so all of them mean the same row.
     */
    private function qualifySubquery(Builder $query, bool $isCallback): Builder
    {
        if (!$this->alias) {
            return $query;
        }

        $query = $query->clone();

        // Each query of a union has its own tables.
        foreach ($query->unions ?? [] as $index => ['query' => $union]) {
            $query->unions[$index]['query'] = $this->qualifySubquery($union instanceof Builder ? $union : $union->toBase(), $isCallback);
        }

        if (!$this->subqueryHasOwnTable($query, includeUnclear: $isCallback)) {
            $this->useAliasInQuery($query, $isCallback);
        }

        return $query;
    }

    private function useAliasInQuery(Builder $query, bool $isCallback): void
    {
        // Leave unqualified columns alone, they can belong to the subquery.
        foreach (['wheres', 'havings'] as $conditions) {
            $query->{$conditions} = $this->qualifyConditions($query->{$conditions}, unqualified: false, isCallback: $isCallback);
        }

        // PostgreSQL compiles the columns of distinct() to DISTINCT ON.
        foreach (['distinct', 'columns', 'groups'] as $columns) {
            if (is_array($query->{$columns})) {
                $query->{$columns} = array_map($this->replaceTableWithAlias(...), $query->{$columns});
            }
        }

        foreach ($query->orders ?? [] as $index => $order) {
            if (isset($order['column'])) {
                $query->orders[$index]['column'] = $this->replaceTableWithAlias($order['column']);
            }
        }

        foreach ($query->joins ?? [] as $index => $join) {
            $query->joins[$index] = $join->clone();
            $this->useAliasInQuery($query->joins[$index], $isCallback);
        }
    }

    protected function useAliasInWhereColumnType(array $where): array
    {
        if (!is_string($where['first']) || !is_string($where['second'])) {
            return $where;
        }

        // if it was already replaced, skip
        if (Str::startsWith($where['first'].'.', $this->alias.'.') || Str::startsWith($where['second'].'.', $this->alias.'.')) {
            return $where;
        }

        // if joining the same table, only replace the correct table.key pair
        $joiningTheSameTable = Str::startsWith($where['first'], "{$this->tableName}.") && Str::startsWith($where['second'], "{$this->tableName}.");

        foreach (['first', 'second'] as $side) {
            if (!$joiningTheSameTable || $where[$side] === $this->tableName.'.'.$this->model?->getKeyName()) {
                $where[$side] = $this->replaceTableWithAlias($where[$side]);
            }
        }

        return $where;
    }

    private function replaceTableWithAlias(mixed $column): mixed
    {
        return is_string($column) && Str::startsWith($column, "{$this->tableName}.")
            ? Str::replaceFirst($this->tableName, $this->alias, $column)
            : $column;
    }

    public function whereNull($columns, $boolean = 'and', $not = false)
    {
        if ($this->alias) {
            $columns = array_map($this->replaceTableWithAlias(...), Arr::wrap($columns));
        }

        return parent::whereNull($columns, $boolean, $not);
    }

    public function newQuery(): self
    {
        $query = new static($this->newParentQuery(), $this->type, $this->tableName, $this->model); // <-- The model param is needed
        $query->alias = $this->alias;

        return $query;
    }

    /**
     * Qualify the given column name by the alias or the table of the joined model.
     */
    public function qualifyColumn(string $column): string
    {
        if (Str::contains($column, '.')) {
            return $column;
        }

        return ($this->alias ?? $this->tableName).'.'.$column;
    }

    public function where($column, $operator = null, $value = null, $boolean = 'and'): self
    {
        // Strings are always columns, even if there is a function with the same name.
        if (!is_string($column) && is_callable($column)) {
            $query = $this->newQuery();
            $column($query);

            return $this->addNestedWhereQuery($query, $boolean);
        }

        if ($this->alias && is_string($column)) {
            $column = $this->qualifyColumn($this->replaceTableWithAlias($column));
        }

        return parent::where($column, $operator, $value, $boolean);
    }

    /**
     * Remove the soft delete condition in case the model implements soft deletes.
     */
    public function withTrashed(): self
    {
        if (!$this->getModel() || !in_array(SoftDeletes::class, class_uses_recursive($this->getModel()), true)) {
            return $this;
        }

        $this->wheres = $this->replaceSoftDeleteConditions($this->wheres, fn () => null);

        return $this;
    }

    /**
     * Remove the soft delete condition in case the model implements soft deletes.
     */
    public function onlyTrashed(): self
    {
        if (!$this->getModel()
            || !in_array(SoftDeletes::class, class_uses_recursive($this->getModel()), true)
        ) {
            return $this;
        }

        $hasCondition = null;

        $this->wheres = $this->replaceSoftDeleteConditions($this->wheres, function ($where) use (&$hasCondition) {
            $hasCondition = true;

            return ['type' => 'NotNull'] + $where;
        });

        if (!$hasCondition) {
            $this->whereNotNull($this->getModel()->getQualifiedDeletedAtColumn());
        }

        return $this;
    }

    /**
     * Join only the pivot table of a many to many relationship. The callback is then for the pivot table.
     */
    public function onlyPivot(): self
    {
        if (is_null($this->onlyPivot)) {
            throw new InvalidArgumentException('Only many to many relationships can use onlyPivot().');
        }

        $this->onlyPivot = true;

        return $this;
    }

    /**
     * Replace the soft delete conditions, or remove them when the replacement is null.
     */
    private function replaceSoftDeleteConditions(array $wheres, Closure $replace): array
    {
        foreach ($wheres as $index => $where) {
            if (isset($where['isFromScope'])) {
                continue;
            }

            if ($where['type'] === 'Null' && Str::contains($where['column'], $this->getModel()->getDeletedAtColumn())) {
                $wheres[$index] = $replace($where);
            } elseif (isset($where['isImplicitGroup'])) {
                $wheres[$index]['query'] = $where['query']->clone();
                $wheres[$index]['query']->wheres = $this->replaceSoftDeleteConditions($where['query']->wheres, $replace);

                if (!$wheres[$index]['query']->wheres) {
                    $wheres[$index] = null;
                }
            }

            // Preserve the next index so callback predicates stay distinct from existing ones.
            if (is_null($wheres[$index])) {
                unset($wheres[$index]);
            }
        }

        return $wheres;
    }

    public function left(): self
    {
        return $this->joinType('left');
    }

    public function right(): self
    {
        return $this->joinType('right');
    }

    public function inner(): self
    {
        return $this->joinType('inner');
    }

    public function joinType(string $joinType): self
    {
        $this->type = $joinType;

        return $this;
    }

    public function __call($name, $arguments)
    {
        if (!$this->getModel()) {
            return;
        }

        if (method_exists($this->getModel(), 'scope'.ucfirst($name))) {
            $scope = 'scope'.ucfirst($name);

            return $this->callLocalScope(fn () => $this->getModel()->{$scope}($this, ...$arguments));
        }

        if ($this->hasLaravelScopeAttribute($name) && version_compare(app()->version(), '12.0.0', '>=')) {
            return $this->callLocalScope(fn () => $this->getModel()->callNamedScope($name, array_merge([$this], $arguments)));
        }

        if (static::hasMacro($name)) {
            return $this->macroCall($name, $arguments);
        }

        $eloquentBuilder = $this->getModel()->newEloquentBuilder($this);
        if (method_exists($eloquentBuilder, $name)) {
            $eloquentBuilder->setModel($this->getModel());

            return $eloquentBuilder->{$name}(...$arguments);
        }

        throw new InvalidArgumentException(sprintf('Method %s does not exist in PowerJoinClause class', $name));
    }

    /**
     * Check if a method has the Laravel Scope attribute.
     */
    protected function hasLaravelScopeAttribute(string $methodName): bool
    {
        if (!method_exists($this->getModel(), $methodName)) {
            return false;
        }

        $reflection = new ReflectionClass($this->getModel());

        if (!$reflection->hasMethod($methodName)) {
            return false;
        }

        $method = $reflection->getMethod($methodName);
        $attributes = $method->getAttributes();

        foreach ($attributes as $attribute) {
            if ($attribute->getName() === 'Illuminate\Database\Eloquent\Attributes\Scope') {
                return true;
            }
        }

        return false;
    }
}
