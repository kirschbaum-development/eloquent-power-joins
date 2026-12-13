<?php

namespace Kirschbaum\PowerJoins\Tests;

use Kirschbaum\PowerJoins\StaticCache;
use Kirschbaum\PowerJoins\Tests\Models\Post;
use Kirschbaum\PowerJoins\Tests\Models\User;

class StaticCacheTest extends TestCase
{
    /** @test */
    public function test_alias_is_not_used_for_another_model_with_the_same_object_id()
    {
        $user = new User();
        $objectId = spl_object_id($user);
        StaticCache::setTableAliasForModel($user, 'u');

        $this->assertSame('u', StaticCache::getTableOrAliasForModel($user));

        unset($user);
        $posts = [];

        do {
            $posts[] = $post = new Post();
        } while (spl_object_id($post) !== $objectId && count($posts) < 100);

        $this->assertSame($objectId, spl_object_id($post));
        $this->assertSame('posts', StaticCache::getTableOrAliasForModel($post));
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
