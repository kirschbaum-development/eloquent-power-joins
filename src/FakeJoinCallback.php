<?php

namespace Kirschbaum\PowerJoins;

/**
 * @method static as(string $alias)
 */
class FakeJoinCallback extends PowerJoinClause
{
    protected ?string $joinType = null;

    public ?bool $onlyPivot = false;

    public function getAlias(): ?string
    {
        return $this->alias;
    }

    public function getJoinType(): ?string
    {
        return $this->joinType;
    }

    /**
     * Only the alias is used, not the conditions.
     */
    protected function useTableAliasInConditions(): self
    {
        return $this;
    }

    public function __call($name, $arguments)
    {
        if ($name === 'as') {
            $this->alias = $arguments[0];
        } elseif ($name === 'joinType') {
            $this->joinType = $arguments[0];
        } elseif ($name === 'left') {
            $this->joinType = 'leftPowerJoin';
        } elseif ($name === 'right') {
            $this->joinType = 'rightPowerJoin';
        } elseif ($name === 'inner') {
            $this->joinType = 'powerJoin';
        }

        return $this;
    }
}
