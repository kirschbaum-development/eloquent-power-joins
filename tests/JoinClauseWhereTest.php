<?php

namespace Kirschbaum\PowerJoins\Tests;

use Kirschbaum\PowerJoins\PowerJoinClause;
use Kirschbaum\PowerJoins\Tests\Models\Comment;
use Kirschbaum\PowerJoins\Tests\Models\Post;

class JoinClauseWhereTest extends TestCase
{
    /** @test */
    public function test_or_where_with_a_closure()
    {
        factory(Comment::class)->create(['approved' => true, 'votes' => 0]);
        factory(Comment::class)->create(['approved' => false, 'votes' => 5]);
        factory(Comment::class)->create(['approved' => false, 'votes' => 0]);

        $query = Post::joinRelationship('comments', function (PowerJoinClause $join) {
            $join->where(function (PowerJoinClause $join) {
                $join->where('comments.approved', true)
                    ->orWhere(fn (PowerJoinClause $join) => $join->where('comments.votes', '>', 1));
            });
        });

        $this->assertQueryContains('and ("comments"."approved" = ? or ("comments"."votes" > ?))', $query->toSql());
        $this->assertCount(2, $query->get());
    }

    /** @test */
    public function test_where_not_with_a_closure()
    {
        factory(Comment::class)->create(['approved' => true]);
        $comment = factory(Comment::class)->create(['approved' => false]);

        $query = Post::joinRelationship('comments', function (PowerJoinClause $join) {
            $join->whereNot(fn (PowerJoinClause $join) => $join->where('comments.approved', true));
        });

        $this->assertQueryContains('and not ("comments"."approved" = ?)', $query->toSql());
        $this->assertEquals([$comment->post_id], $query->pluck('posts.id')->all());
    }

    /** @test */
    public function test_where_with_a_column_named_like_a_function()
    {
        $query = Post::joinRelationship('comments', function (PowerJoinClause $join) {
            $join->where('date', '2026-01-01')->where('key', 'value');
        });

        $this->assertQueryContains('and "date" = ? and "key" = ?', $query->toSql());

        $query = Post::joinRelationship('comments', function (PowerJoinClause $join) {
            $join->as('c')->where('date', '2026-01-01')->where('key', 'value');
        });

        $this->assertQueryContains('and "c"."date" = ? and "c"."key" = ?', $query->toSql());
    }

    /** @test */
    public function test_nested_conditions_use_the_alias()
    {
        $approved = factory(Comment::class)->create(['approved' => true, 'votes' => 5]);
        factory(Comment::class)->create(['approved' => true, 'votes' => 0]);

        $query = Post::joinRelationship('comments', function (PowerJoinClause $join) {
            $join->as('c')->where(function (PowerJoinClause $join) {
                $join->where('approved', true)->where('comments.votes', 5);
            });
        });

        $this->assertQueryContains('and ("c"."approved" = ? and "c"."votes" = ?)', $query->toSql());
        $this->assertEquals([$approved->post_id], $query->pluck('posts.id')->all());

        $query = Post::joinRelationship('comments', function (PowerJoinClause $join) {
            $join->as('c')->where(['approved' => true, 'comments.votes' => 5]);
        });

        $this->assertQueryContains('and ("c"."approved" = ? and "c"."votes" = ?)', $query->toSql());
        $this->assertEquals([$approved->post_id], $query->pluck('posts.id')->all());
    }

    /** @test */
    public function test_nested_null_checks_accept_multiple_columns_with_an_alias()
    {
        $comment = factory(Comment::class)->create();

        $query = Post::joinRelationship('comments', function (PowerJoinClause $join) {
            $join->as('c')->where(fn ($q) => $q->whereNotNull(['c.approved', 'comments.votes']));
        });

        $this->assertQueryContains('and ("c"."approved" is not null and "c"."votes" is not null)', $query->toSql());
        $this->assertEquals([$comment->id], $query->pluck('c.id')->all());
    }

    /** @test */
    public function test_nested_on_preserves_previous_conditions_and_bindings()
    {
        $post = factory(Post::class)->create();
        $attributes = ['post_id' => $post->id, 'user_id' => $post->user_id];
        $matching = factory(Comment::class)->create($attributes + ['votes' => 2]);
        factory(Comment::class)->create($attributes + ['votes' => 3]);
        factory(Comment::class)->create(['post_id' => $post->id, 'votes' => 1]);

        $query = Post::joinRelationship('comments', function (PowerJoinClause $join) {
            $join->as('c')->where(fn ($q) => $q->whereIn('c.votes', [1, 2])->on('c.user_id', '=', 'posts.user_id'));
        });

        $this->assertSame([1, 2], $query->getBindings());
        $this->assertEquals([$matching->id], $query->pluck('c.id')->all());
    }

    /** @test */
    public function test_where_with_an_alias_leaves_columns_of_other_tables_alone()
    {
        $query = Post::joinRelationship('comments', function (PowerJoinClause $join) {
            $join->as('c')->where('posts.published', true);
        });

        $this->assertQueryContains('and "posts"."published" = ?', $query->toSql());
        $this->assertCount(0, $query->get());
    }
}
