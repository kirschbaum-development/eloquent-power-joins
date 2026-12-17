<?php

namespace Kirschbaum\PowerJoins\Mixins;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\Relation;

class QueryRelationshipExistence
{
    public function getGroupBy()
    {
        return function () {
            return $this->getQuery()->getGroupBy();
        };
    }

    public function getScopes()
    {
        return function () {
            return $this->scopes;
        };
    }

    public function getSelect()
    {
        return function () {
            return $this->getQuery()->getSelect();
        };
    }

    protected function getRelationWithoutConstraintsProxy()
    {
        return function (string $name, ?Model $model = null): Relation {
            $model ??= $this->getModel();

            if (method_exists(Relation::class, 'noConstraintsForRelation')) {
                return Relation::noConstraintsForRelation(fn () => $model->{$name}());
            }

            // Older Laravel versions disable constraints on unrelated lazy loads as well.
            return $model->{$name}()->withoutPowerJoinParentConstraints();
        };
    }
}
