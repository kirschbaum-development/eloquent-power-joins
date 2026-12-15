<?php

namespace Kirschbaum\PowerJoins\Tests;

use Kirschbaum\PowerJoins\StaticCache;
use Kirschbaum\PowerJoins\Tests\Models\Post;
use Kirschbaum\PowerJoins\Tests\Models\User;

class StaticCacheTest extends TestCase
{
    /** @test */
    public function test_destroying_a_model_removes_only_its_alias()
    {
        StaticCache::clear();

        $user = new User();
        $post = new Post();
        StaticCache::setTableAliasForModel($user, 'u');
        StaticCache::setTableAliasForModel($post, 'p');

        $this->assertSame('u', StaticCache::getTableOrAliasForModel($user));

        unset($user);

        $this->assertCount(1, StaticCache::$powerJoinAliasesCache);
        $this->assertSame('p', StaticCache::getTableOrAliasForModel($post));
        $this->assertSame('users', StaticCache::getTableOrAliasForModel(new User()));
    }

    /** @test */
    public function test_aliases_are_removed_together_with_the_query()
    {
        StaticCache::clear();

        User::query()->from('users as u')->joinRelationship('posts')->toSql();
        User::joinRelationshipUsingAlias('commentsThroughPosts')->toSql();
        gc_collect_cycles();

        $this->assertCount(0, StaticCache::$powerJoinAliasesCache);
    }
}
