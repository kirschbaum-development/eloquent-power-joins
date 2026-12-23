<?php

namespace Kirschbaum\PowerJoins;

use Closure;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Database\Eloquent\SoftDeletingScope;
use Illuminate\Database\Query\Builder;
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
     * The conditions from before the running callback, if there is one.
     */
    protected ?array $conditionsBeforeCallback = null;

    /**
     * The alias from before the running callback, if there is one.
     */
    protected ?string $aliasBeforeCallback = null;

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
        $this->tableIsAmbiguous = $this->queryUsesTable($parentQuery);
    }

    /**
     * Run the callback of the join. Its conditions use the alias, and an OR can't bypass the existing conditions.
     */
    public function applyCallback(callable $callback, bool $keepLeadingOr = true): self
    {
        $original = $this->conditionsBeforeCallback = $this->wheres;
        $this->aliasBeforeCallback = $this->alias;
        $this->addGlobalScopes = false;

        try {
            $callback($this);
        } finally {
            $addGlobalScopes = $this->addGlobalScopes;
            $this->conditionsBeforeCallback = $this->addGlobalScopes = null;
        }

        $added = array_diff_key($this->wheres, $original);

        if ($this->alias) {
            $added = array_map($this->useAliasInCallbackCondition(...), $added);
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
            $this->wheres[0]['hasExistingConditions'] = true;
        }

        return $this;
    }

    /**
     * Whether the table name means a table of the query.
     */
    private function queryUsesTable(Builder $query): bool
    {
        if ($this->isNamedAsTable($query->from, $query)) {
            return true;
        }

        foreach ($query->joins ?? [] as $join) {
            if ($this->isNamedAsTable($join->table, $query)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a table expression has a table or an alias with the name of the joined table.
     */
    private function isNamedAsTable(mixed $table, Builder $query): bool
    {
        $name = $this->tableName;

        if ($table instanceof Expression) {
            // Raw SQL already has the table prefix, and the columns get it later.
            $name = $query->getConnection()->getTablePrefix().$name;
            $table = (string) $table->getValue($query->getGrammar());

            // Large SQL is slow to split, and most of it doesn't have the name.
            if (stripos($table, $name) === false) {
                return false;
            }

            $table = $this->withoutSubqueries($table);
        }

        // A table with an alias can't be used by its own name.
        return is_string($table) && preg_match('/(?:^|[\s.,"\'`\[])'.preg_quote($name, '/').'["\'`\]]?+(?![\w-]|\s*\.|\s+as\s)/i', $table) === 1;
    }

    /**
     * Remove the parts of raw SQL that don't name a table of the outer query: subqueries and text values.
     */
    private function withoutSubqueries(string $sql): string
    {
        $visible = $groups = [];
        // Whether the current parentheses have the arguments of a function, a list or a condition, instead of tables.
        $isExpression = false;

        foreach (preg_split('/(\'[^\']*+\'|"[^"]*+"|`[^`]*+`|[()])/', $sql, flags: PREG_SPLIT_DELIM_CAPTURE) as $part) {
            // The keywords and operators below have at most 7 characters.
            $before = $visible ? substr(end($visible), -8) : '';

            if ($part === '(') {
                $groups[] = [count($visible), $isExpression];
                $isExpression = $isExpression || !preg_match('/(?:^|,|\bjoin)$/i', $before);
            } elseif ($part === ')') {
                [$start, $isExpression] = array_pop($groups) ?? [null, false];

                // Parentheses can also group joins, and those tables stay visible.
                if (!is_null($start) && preg_match('/^(?:select|with|values|table|union|intersect|except|minus)\b/i', $visible[$start] ?? '')) {
                    while (count($visible) > $start) {
                        array_pop($visible);
                    }
                }
            } elseif (str_starts_with($part, "'")) {
                // SQLite also accepts single quotes around the names of tables. A text is a value inside
                // an expression, or after a known operator. The slash can also be the end of a comment.
                if (!$isExpression && !preg_match('/(?:[=<>~|+*%-]|(?<!\*)\/|\b(?:is|not|i?like|glob|regexp|between|and|or|when|then|else))$/i', $before)) {
                    $visible[] = $part;
                }
            } elseif (trim($part) !== '') {
                $visible[] = trim($part);
            }
        }

        return implode(' ', $visible);
    }

    protected function useAliasInCallbackCondition(array $where): array
    {
        if ($where['type'] === 'Nested') {
            $where['query'] = $where['query']->clone();
            $where['query']->wheres = array_map($this->useAliasInCallbackCondition(...), $where['query']->wheres);

            return $where;
        }

        // Comparisons and subqueries can refer to the other table with the same name.
        if ($this->tableIsAmbiguous && ($where['type'] === 'Column' || isset($where['query']))) {
            return $where;
        }

        return $this->qualifyCondition($where, unqualified: false);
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

        foreach ($this->model->getGlobalScopes() as $scope) {
            if ($scope instanceof SoftDeletingScope) {
                continue;
            }

            $this->applyCallback(
                fn () => $scope instanceof Closure ? $scope->call($this, $this) : (new $scope())->apply($this, $this->model),
                keepLeadingOr: false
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

        $wheres = $this->wheres;

        if (!is_null($this->conditionsBeforeCallback)) {
            // The conditions of a callback are handled when it ends, unless the table name can mean another table.
            $added = $this->tableIsAmbiguous ? array_diff_key($wheres, $this->conditionsBeforeCallback) : [];
            // The existing conditions are only missing the alias if the callback has set it.
            $existing = $this->alias === $this->aliasBeforeCallback ? [] : $this->conditionsBeforeCallback;
            $wheres = array_intersect_key($wheres, $existing) + $added;
        }

        foreach ($wheres as $index => $where) {
            if ($where['type'] === 'Column') {
                $this->wheres[$index] = $this->useAliasInWhereColumnType($where);
            } elseif (isset($where['column'])) {
                $this->wheres[$index]['column'] = $this->replaceTableWithAlias($where['column']);
            }
        }

        return $this;
    }

    /**
     * Qualify the columns of a condition by the alias or the table of the joined model, raw SQL is kept as it is.
     */
    public function qualifyCondition(array $where, bool $unqualified = true): array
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

        // The columns of a subquery without a table belong to the table of the subquery.
        if ($where['type'] === 'Nested' || (isset($where['query']) && !$this->queryUsesTable($where['query']))) {
            $where['query'] = $where['query']->clone();
            $where['query']->wheres = array_map(
                fn (array $condition) => $this->qualifyCondition($condition, $unqualified && $where['type'] === 'Nested'),
                $where['query']->wheres
            );
        }

        return $where;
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
        $query->tableIsAmbiguous = $this->tableIsAmbiguous;
        $query->conditionsBeforeCallback = is_null($this->conditionsBeforeCallback) ? null : [];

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
            if ($where['type'] === 'Null' && Str::contains($where['column'], $this->getModel()->getDeletedAtColumn())) {
                $wheres[$index] = $replace($where);
            } elseif (isset($where['hasExistingConditions'])) {
                $wheres[$index]['query'] = $where['query']->clone();
                $wheres[$index]['query']->wheres = $this->replaceSoftDeleteConditions($where['query']->wheres, $replace);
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

            return $this->getModel()->{$scope}($this, ...$arguments);
        }

        if ($this->hasLaravelScopeAttribute($name) && version_compare(app()->version(), '12.0.0', '>=')) {
            return $this->getModel()->callNamedScope($name, array_merge([$this], $arguments));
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
