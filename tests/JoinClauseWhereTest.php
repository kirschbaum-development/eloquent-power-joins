<?php

namespace Kirschbaum\PowerJoins\Tests;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Kirschbaum\PowerJoins\PowerJoinClause;
use Kirschbaum\PowerJoins\Tests\Models\Builder\PostBuilder;
use Kirschbaum\PowerJoins\Tests\Models\Category;
use Kirschbaum\PowerJoins\Tests\Models\Comment;
use Kirschbaum\PowerJoins\Tests\Models\Group;
use Kirschbaum\PowerJoins\Tests\Models\Image;
use Kirschbaum\PowerJoins\Tests\Models\Post;
use Kirschbaum\PowerJoins\Tests\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;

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

    public static function orConditions(): array
    {
        $related = fn ($join) => $join->where('posts.published', true)->orWhere('posts.reviewed', true);

        return [
            'hasMany' => [User::class, 'posts', $related],
            'belongsToMany' => [Group::class, 'posts', $related],
            'pivot table' => [Group::class, 'posts', ['post_groups' => fn ($join) => $join->where('post_groups.post_id', '>', 0)->orWhereNull('post_groups.assigned_at')]],
            'belongsTo' => [Comment::class, 'post', $related],
            'morphTo' => [Image::class, 'imageable', $related, Post::class],
            'intermediate table' => [User::class, 'commentsThroughPosts', $related],
            'far table' => [User::class, 'commentsThroughPosts', ['comments' => fn ($join) => $join->where('comments.approved', true)->orWhere('comments.votes', 0)]],
        ];
    }

    /** @test */
    #[DataProvider('orConditions')]
    public function test_or_conditions_do_not_bypass_the_relationship(string $model, string $relationship, callable|array $callback, ?string $morphable = null)
    {
        [$post, $deleted] = factory(Post::class, 2)->states('published', 'reviewed')->create();
        foreach ([$post, $deleted] as $related) {
            factory(Comment::class)->create(['post_id' => $related->id, 'user_id' => $related->user_id]);
            factory(Image::class)->create(['imageable_type' => Post::class, 'imageable_id' => $related->id]);
            factory(Group::class)->create()->posts()->attach($related);
        }
        $deleted->delete();

        $this->assertCount(1, $model::joinRelationship($relationship, $callback, morphable: $morphable)->get());
        $this->assertCount(1, $model::powerJoinHas($relationship, callback: $callback, morphable: $morphable)->get());
    }

    /** @test */
    public function test_a_callback_starting_with_an_or_extends_the_join_condition()
    {
        $user = factory(User::class)->create();
        $post = factory(Post::class)->create(['user_id' => $user->id]);
        $other = factory(Post::class)->create(['category_id' => $user->id + 100]);
        $ids = fn ($callback) => User::whereKey($user->id)->joinRelationship('posts', $callback)->orderBy('posts.id')->pluck('posts.id')->all();

        $this->assertEquals([$post->id, $other->id], $ids(fn ($join) => $join->orWhere('posts.category_id', $user->id + 100)));
        $this->assertEquals([$post->id], $ids(
            fn ($join) => $join->orWhere('posts.category_id', $user->id + 100)->where('posts.slug', 'missing')->orWhere('posts.id', 0)
        ));
    }

    public static function conditionsWithTheTableName(): array
    {
        return [
            'whereIn' => [fn ($join, $post) => $join->whereIn('posts.id', [$post->id])],
            'whereNotIn' => [fn ($join, $post) => $join->whereNotIn('posts.id', [$post->id + 1])],
            'whereBetween' => [fn ($join, $post) => $join->whereBetween('posts.id', [$post->id, $post->id])],
            'whereDate' => [fn ($join) => $join->whereDate('posts.created_at', '2026-01-01')],
            'whereColumn' => [fn ($join) => $join->whereColumn('posts.created_at', 'posts.updated_at')],
            'whereColumn with the alias and the table name' => [fn ($join) => $join->whereColumn('p.created_at', 'posts.updated_at')],
            'whereColumn with raw SQL' => [fn ($join) => $join->whereColumn(DB::raw('p.created_at'), 'posts.updated_at')],
            'on' => [fn ($join) => $join->on('posts.created_at', '=', 'posts.updated_at')],
            'nested' => [fn ($join, $post) => $join->where(fn ($join) => $join->whereIn('posts.id', [$post->id])->on('posts.user_id', '=', 'users.id'))],
            'whereExists' => [fn ($join) => $join->whereExists(fn ($query) => $query->from('comments')->whereColumn('comments.post_id', 'posts.id'))],
        ];
    }

    /** @test */
    #[DataProvider('conditionsWithTheTableName')]
    public function test_conditions_with_the_table_name_use_the_alias(Closure $condition)
    {
        $post = factory(Post::class)->create(['created_at' => '2026-01-01', 'updated_at' => '2026-01-01']);
        factory(Comment::class)->create(['post_id' => $post->id]);
        factory(Post::class)->create(['created_at' => '2026-02-01', 'updated_at' => '2026-03-01']);

        $query = User::joinRelationship('posts', fn ($join) => $condition($join->as('p'), $post));

        $this->assertEquals([$post->id], $query->pluck('p.id')->all());
        $this->assertCount(1, User::powerJoinWhereHas('posts', fn ($join) => $condition($join, $post)->as('p'))->get());
    }

    public static function subqueriesWithTheTableName(): array
    {
        return [
            'join' => [fn ($query) => $query->from('comments')->join('posts', 'posts.id', '=', 'comments.post_id')->where('posts.published', true)],
            'alias' => [fn ($query) => $query->from('comments as posts')->where('posts.votes', 5)],
            'alias of a join' => [fn ($query) => $query->from('users')->join('comments as posts', 'posts.user_id', '=', 'users.id')->where('posts.votes', 5)],
            'join inside a join' => [fn ($query) => $query->from('users')->join('comments', fn ($join) => $join
                ->join('posts', 'posts.id', '=', 'comments.post_id')
                ->on('comments.user_id', '=', 'users.id')
            )->where('posts.published', true)],
            'raw join inside a join' => [fn ($query) => $query->from('users')->join('comments', fn ($join) => $join
                ->join(DB::raw('posts'), 'posts.id', '=', 'comments.post_id')
                ->on('comments.user_id', '=', 'users.id')
            )->where('posts.published', true)],
            'raw join' => [fn ($query) => $query->fromRaw('posts join comments on comments.post_id = posts.id')->where('posts.published', true)],
            'raw alias' => [fn ($query) => $query->fromRaw('comments posts')->where('posts.votes', 5)],
            'raw list' => [fn ($query) => $query->fromRaw('posts, comments')->whereColumn('comments.post_id', 'posts.id')->where('posts.published', true)],
        ];
    }

    /** @test */
    #[DataProvider('subqueriesWithTheTableName')]
    public function test_a_subquery_with_its_own_table_of_the_same_name_does_not_use_the_alias(Closure $subquery)
    {
        $post = factory(Post::class)->states('published')->create();
        $other = factory(Post::class)->states('unpublished')->create();
        factory(Comment::class)->create(['post_id' => $post->id, 'votes' => 5]);

        $query = User::joinRelationship('posts', fn ($join) => $join->as('p')->whereExists($subquery));

        $this->assertEquals([$post->id, $other->id], $query->whereKey([$post->user_id, $other->user_id])->orderBy('p.id')->pluck('p.id')->all());
    }

    /** @test */
    public function test_a_callback_can_join_the_table_again()
    {
        [$first, $second] = factory(Post::class, 2)->create(['user_id' => factory(User::class)->create()->id]);

        $query = User::joinRelationship('posts', fn ($join) => $join
            ->as('p')
            ->join('posts', 'posts.user_id', '=', 'p.user_id')
            ->where(fn ($join) => $join->whereColumn('posts.id', '<', 'p.id')));

        $this->assertEquals([$second->id], $query->pluck('p.id')->all());

        // Here on() uses the alias before the callback joins the other table.
        $query = User::joinRelationship('posts', fn ($join) => $join
            ->as('p')
            ->on('posts.id', '=', 'users.id')
            ->join('posts', 'posts.user_id', '=', 'p.user_id'));

        $this->assertQueryContains('and p.id = users.id', $query->toSql());
    }

    /** @test */
    public function test_a_relationship_uses_its_alias_when_its_raw_sql_has_the_table_name()
    {
        [$first, $last] = factory(Post::class, 2)->create(['user_id' => factory(User::class)->create()->id]);
        factory(Comment::class)->create(['post_id' => $first->id]);

        $subqueries = [
            'another alias of the table' => fn ($query) => $query->fromRaw('posts newer')->whereColumn('newer.id', '>', 'posts.id'),
            'the name as a text' => fn ($query) => $query->fromRaw("comments join users on users.id = comments.user_id and users.name not in ('admin', 'posts')")->whereColumn('comments.post_id', 'posts.id'),
        ];

        foreach ($subqueries as $case => $subquery) {
            User::resolveRelationUsing('firstPosts', fn (User $user) => $user->hasMany(Post::class)->whereExists($subquery));

            $query = User::joinRelationship('posts')->joinRelationship('firstPosts', 'p')->where('posts.id', $last->id);

            $this->assertEquals([$first->id], $query->pluck('p.id')->all(), $case);
        }
    }

    /** @test */
    public function test_a_relationship_keeps_the_table_name_when_it_is_the_alias_of_its_raw_subquery()
    {
        User::resolveRelationUsing('ratedPosts', fn (User $user) => $user->hasMany(Post::class)->whereExists(
            fn ($query) => $query->fromSub(Comment::query(), 'posts')->where('posts.votes', 5)
        ));

        $this->assertQueryContains('as posts where posts.votes = ?', User::joinRelationship('ratedPosts', 'p')->toSql());

        // With a schema, the alias of the subquery is another name.
        $model = new class extends Post {
            protected $table = 'blog.posts';
        };
        User::resolveRelationUsing('blogPosts', fn (User $user) => $user->hasMany($model::class, 'user_id')->whereExists(
            fn ($query) => $query->fromSub(Comment::query(), 'posts')->whereColumn('posts.post_id', 'blog.posts.id')
        ));

        $this->assertQueryContains('as posts where posts.post_id = p.id', User::joinRelationship('blogPosts', 'p')->toSql());
    }

    /** @test */
    public function test_a_subquery_can_write_a_table_with_a_schema_in_another_way()
    {
        $model = new class extends Post {
            protected $table = 'blog.posts';
        };
        User::resolveRelationUsing('blogPosts', fn (User $user) => $user->hasMany($model::class, 'user_id'));

        foreach (['posts', 'comments as posts', DB::raw('"blog"."posts"'), DB::raw('blog . posts')] as $table) {
            $query = User::joinRelationship('blogPosts', fn ($join) => $join->as('p')->whereExists(
                fn ($query) => $query->from($table)->where('blog.posts.published', true)
            ));

            $this->assertQueryContains('where blog.posts.published = ?', $query->toSql());
        }

        $query = User::joinRelationship('blogPosts', fn ($join) => $join->as('p')->whereExists(
            fn ($query) => $query->from('comments')->whereColumn('comments.post_id', 'blog.posts.id')
        ));

        $this->assertQueryContains('where comments.post_id = p.id', $query->toSql());
    }

    /** @test */
    public function test_a_subquery_can_write_its_alias_in_another_case()
    {
        $query = User::joinRelationship('posts', fn ($join) => $join->as('p')->whereExists(
            fn ($query) => $query->from('comments as POSTS')->where('posts.votes', 5)
        ));

        $this->assertQueryContains('from comments as POSTS where posts.votes = ?', $query->toSql());
    }

    /** @test */
    public function test_a_subquery_with_its_own_table_with_the_alias_of_the_join_keeps_its_names()
    {
        // Comparing p.user_id with itself would make NOT EXISTS reject every post.
        $query = User::joinRelationship('posts', fn ($join) => $join->as('p')->whereNotExists(
            fn ($query) => $query->from('posts as p')->whereColumn('p.user_id', 'posts.user_id')
        ));

        $this->assertQueryContains('from posts as p where p.user_id = posts.user_id', $query->toSql());

        $query = User::joinRelationship('posts', fn ($join) => $join->as('p')->whereNotExists(
            fn ($query) => $query->fromSub(Comment::select('user_id'), 'p')->whereColumn('p.user_id', 'posts.user_id')
        ));

        $this->assertQueryContains('as p where p.user_id = posts.user_id', $query->toSql());
    }

    /** @test */
    public function test_a_subquery_uses_the_alias_in_its_groups_havings_and_orders()
    {
        $query = User::joinRelationship('posts', fn ($join) => $join->as('p')->whereExists(
            fn ($query) => $query->from('comments')
                ->groupBy('comments.id', 'posts.id')
                ->having(fn ($query) => $query->having('posts.id', '>', 0))
                ->orderBy('posts.id')
        ));

        $this->assertQueryContains('group by comments.id, p.id having (p.id > ?) order by p.id', $query->toSql());
    }

    /** @test */
    public function test_a_relationship_with_its_own_table_keeps_a_main_alias_that_only_differs_in_case()
    {
        $query = Category::from('categories as Categories')->joinRelationship('parent', 'p');

        $this->assertQueryContains('on Categories.parent_id = p.id', $query->toSql());
    }

    public static function callbacksWithLocalScopes(): array
    {
        $aOrB = fn ($query) => $query->where('posts.title', 'a')->orWhere('posts.title', 'b');

        return [
            'an OR before the scope' => [fn ($query) => $aOrB($query)->published()],
            'an OR in the scope' => [fn ($query) => $query->where('posts.title', 'b')->publishedOrTitled('a')],
            'an OR on both sides' => [fn ($query) => $aOrB($query)->publishedOrTitled('a')],
            'an OR after the scope' => [fn ($query) => $query->published()->orWhere('posts.title', 'b')],
            'a scope that starts with an OR' => [fn ($query) => $query->where('posts.title', 'a')->orTitled('b')->published()],
            'a scope that calls a scope' => [fn ($query) => $query->publishedB()],
            'in a closure' => [fn ($query) => $query->where(fn ($query) => $aOrB($query)->published())],
            'scopes()' => [fn ($query) => $aOrB($query)->scopes(['published', 'titled' => 'b'])],
            'a scope that adds nothing' => [fn ($query) => $aOrB($query)->titled(null)->where('posts.published', true)],
            'a scope after one that fails' => [function ($query) use ($aOrB) {
                try {
                    $aOrB($query)->failing();
                } catch (RuntimeException) {
                }

                return $query->published();
            }],
            'a scope that fails' => [function ($query) use ($aOrB) {
                try {
                    $aOrB($query)->failing();
                } catch (RuntimeException) {
                }

                return $query->where('posts.published', true);
            }],
        ];
    }

    /** @test */
    #[DataProvider('callbacksWithLocalScopes')]
    public function test_local_scopes_filter_the_same_rows_as_in_the_model(Closure $callback)
    {
        $post = new class extends Post {
            protected $table = 'posts';

            public function scopePublishedOrTitled($query, string $title): void
            {
                $query->where('posts.published', true)->orWhere('posts.title', $title);
            }

            public function scopeOrTitled($query, string $title): void
            {
                $query->orWhere('posts.title', $title);
            }

            public function scopeTitled($query, ?string $title)
            {
                return $query->when($title, fn ($query) => $query->where('posts.title', $title));
            }

            public function scopeFailing($query): void
            {
                $query->where('posts.title', '!=', 'b');

                throw new RuntimeException();
            }

            public function scopePublishedB($query): void
            {
                $query->publishedOrTitled('a')->where('posts.title', 'b');
            }
        };
        User::resolveRelationUsing('scopedPosts', fn (User $user) => $user->hasMany($post::class, 'user_id'));

        foreach (['a', 'b', 'c'] as $title) {
            factory(Post::class)->create(['title' => $title, 'published' => true]);
            factory(Post::class)->create(['title' => $title, 'published' => false]);
        }

        $expected = $callback($post->newQuery())->orderBy('posts.id')->pluck('posts.id')->all();

        $this->assertEquals($expected, User::joinRelationship('scopedPosts', $callback)->orderBy('posts.id')->pluck('posts.id')->all());
        // The alias is also used in the conditions that a scope has already grouped.
        $this->assertEquals($expected, User::joinRelationship('scopedPosts', fn ($join) => $callback($join)->as('p'))->orderBy('p.id')->pluck('p.id')->all());
    }

    /** @test */
    public function test_scopes_can_require_an_eloquent_builder()
    {
        $post = new class extends Post {
            protected $table = 'posts';

            public function scopeTyped(Builder $query, string $title): Builder
            {
                return $query->where('posts.title', $title);
            }
        };
        User::resolveRelationUsing('typedPosts', fn (User $user) => $user->hasMany($post::class, 'user_id'));

        $query = User::joinRelationship('typedPosts', fn ($join) => $join
            ->where('posts.title', 'a')
            ->orWhere('posts.published', true)
            ->scopes(['typed' => 'b'])
            ->typed('c')
            ->as('p'));

        $this->assertQueryContains('and (p.title = ? or p.published = ?) and p.title = ? and p.title = ?', $query->toSql());
    }

    /** @test */
    public function test_scopes_called_on_an_eloquent_builder_filter_the_same_rows_as_in_the_model()
    {
        $post = new class extends Post {
            protected $table = 'posts';

            public function newEloquentBuilder($query): PostBuilder
            {
                return new class($query) extends PostBuilder {
                    public function publishedAOrB(): self
                    {
                        return $this->where('posts.title', 'a')->orWhere('posts.title', 'b')->published();
                    }
                };
            }

            public function scopePublishedBOrA(Builder $query): void
            {
                $query->where('posts.title', 'b')->orWhere('posts.title', 'a')->published();
            }
        };
        User::resolveRelationUsing('builderPosts', fn (User $user) => $user->hasMany($post::class, 'user_id'));

        foreach (['a', 'b', 'c'] as $title) {
            factory(Post::class)->create(['title' => $title, 'published' => true]);
            factory(Post::class)->create(['title' => $title, 'published' => false]);
        }

        foreach ([
            'builder method' => fn ($query) => $query->publishedAOrB(),
            'scope run by scopes()' => fn ($query) => $query->scopes('publishedBOrA'),
            'call after scopes()' => fn ($query) => $query->scopes('published')->where('posts.title', 'a')->orWhere('posts.title', 'b')->published(),
        ] as $case => $callback) {
            $expected = $callback($post->newQuery())->orderBy('posts.id')->pluck('posts.id')->all();

            $this->assertEquals($expected, User::joinRelationship('builderPosts', $callback)->orderBy('posts.id')->pluck('posts.id')->all(), $case);
            $this->assertEquals($expected, User::joinRelationship('builderPosts', function ($join) use ($callback) {
                $join->as('p');
                $callback($join);
            })->orderBy('p.id')->pluck('p.id')->all(), "{$case}, with an alias");
        }
    }

    /** @test */
    public function test_soft_delete_methods_only_change_the_condition_of_the_relationship()
    {
        $post = new class extends Post {
            protected $table = 'posts';

            public function scopeVisible($query): void
            {
                $query->whereNull('posts.deleted_at')->orWhere('posts.published', true);
            }

            public function scopeActive($query): void
            {
                $query->whereNull('posts.deleted_at');
            }

            public function scopeOrActive($query): void
            {
                $query->orWhereNull('posts.deleted_at');
            }

            public function scopeWithId($query): void
            {
                $query->where('posts.id', '>', 0);
            }

            public function scopeVisibleWithTrashed($query): void
            {
                $query->whereNull('posts.deleted_at')->orWhere('posts.published', true)->withTrashed();
            }
        };
        User::resolveRelationUsing('visiblePosts', fn (User $user) => $user->hasMany($post::class, 'user_id'));

        foreach (['a' => null, 'b' => now()] as $title => $deletedAt) {
            factory(Post::class)->create(['title' => $title, 'published' => true, 'deleted_at' => $deletedAt]);
            factory(Post::class)->create(['title' => $title, 'published' => false, 'deleted_at' => $deletedAt]);
        }

        foreach ([
            'scope without an OR' => fn ($query) => $query->active()->withTrashed(),
            'scope with an OR' => fn ($query) => $query->visible()->withTrashed(),
            'scope with an OR, onlyTrashed()' => fn ($query) => $query->visible()->onlyTrashed(),
            'scopes()' => fn ($query) => $query->scopes('visible')->withTrashed(),
            'scopes(), onlyTrashed()' => fn ($query) => $query->scopes('visible')->onlyTrashed(),
            'scope that starts with an OR' => fn ($query) => $query->where('posts.title', 'b')->where('posts.published', true)->orActive()->withTrashed(),
            'scopes() that starts with an OR' => fn ($query) => $query->where('posts.title', 'b')->where('posts.published', true)->scopes('orActive')->withTrashed(),
            'scopes() that starts with an OR, onlyTrashed()' => fn ($query) => $query->where('posts.title', 'b')->where('posts.published', true)->scopes('orActive')->onlyTrashed(),
            'scope before an OR and another scope' => fn ($query) => $query->visible()->orWhere('posts.id', 0)->withId()->withTrashed(),
            'inside the scope' => fn ($query) => $query->visibleWithTrashed(),
            'inside the scope, scopes()' => fn ($query) => $query->scopes('visibleWithTrashed'),
            'condition of the callback' => fn ($query) => $query->whereNull('posts.deleted_at')->orWhere('posts.published', true)->withTrashed(),
        ] as $case => $callback) {
            $expected = $callback($post->newQuery())->orderBy('posts.id')->pluck('posts.id')->all();

            $this->assertEquals($expected, User::joinRelationship('visiblePosts', $callback)->orderBy('posts.id')->pluck('posts.id')->all(), $case);
        }
    }

    /** @test */
    public function test_an_alias_after_a_local_scope_is_used_in_the_grouped_conditions()
    {
        // The query has the table twice, so only as() can tell that the first condition is about the joined table.
        $query = User::crossJoin('posts')->joinRelationship('posts', fn ($join) => $join
            ->whereColumn('posts.updated_at', '>', 'users.created_at')
            ->orWhere('posts.title', 'a')
            ->published()
            ->as('p'));

        $this->assertQueryContains('and (p.updated_at > users.created_at or p.title = ?) and p.published = ?', $query->toSql());
    }

    /** @test */
    public function test_a_raw_join_in_parentheses_keeps_the_table_name()
    {
        $tables = DB::raw('(posts cross join comments) as x');

        $query = User::joinRelationship('posts', fn ($join) => $join->as('p')->whereExists(fn ($query) => $query->from($tables)->where('posts.id', 1)));

        $this->assertQueryContains('as x where posts.id = ?', $query->toSql());

        $query = User::crossJoin($tables)->joinRelationship('posts', fn ($join) => $join->as('p')->whereColumn('posts.id', '<', 'p.id'));

        $this->assertQueryContains('and posts.id < p.id', $query->toSql());
    }

    /** @test */
    public function test_a_subquery_that_only_selects_a_column_with_the_alias_of_the_join_uses_the_alias()
    {
        $query = User::joinRelationship('posts', fn ($join) => $join->as('p')->whereExists(
            fn ($query) => $query->fromSub(Comment::select('post_id', 'votes as p'), 'c')->whereColumn('c.post_id', 'posts.id')
        ));

        $this->assertQueryContains('as c where c.post_id = p.id', $query->toSql());
    }

    /** @test */
    public function test_a_table_with_a_similar_name_does_not_keep_the_table_name_in_the_callback()
    {
        [$post, $other] = factory(Post::class, 2)->create(['user_id' => factory(User::class)->create()->id]);
        factory(Comment::class)->create(['post_id' => $post->id, 'user_id' => $post->user_id]);

        $query = User::join(DB::raw('comments as recent_posts'), 'recent_posts.user_id', '=', 'users.id')
            ->joinRelationship('posts', fn ($join) => $join->as('p')->whereColumn('recent_posts.post_id', 'posts.id'));

        $this->assertEquals([$post->id], $query->pluck('p.id')->all());
    }

    /** @test */
    public function test_conditions_of_a_table_joined_to_itself()
    {
        $parent = factory(Category::class)->create(['title' => 'b']);
        $first = factory(Category::class)->create(['parent_id' => $parent->id, 'title' => 'a']);
        $last = factory(Category::class)->create(['parent_id' => $parent->id, 'title' => 'c']);
        $ids = fn ($callback) => Category::joinRelationship('children', fn ($join) => $callback($join->as('c')))->pluck('c.id')->all();

        // Values are compared with the joined table, columns can be compared with the parent table.
        $this->assertEquals([$last->id], $ids(fn ($join) => $join->whereIn('categories.id', [$last->id])));
        $this->assertEquals([$last->id], $ids(fn ($join) => $join->whereColumn('c.title', '>', 'categories.title')));
        $this->assertEquals([], $ids(fn ($join) => $join->whereColumn('categories.parent_id', 'categories.parent_id')));

        $query = Category::fromRaw('categories')->joinRelationship('children', fn ($join) => $join->as('c')->whereColumn('categories.id', '>', 'categories.parent_id'));
        $this->assertCount(0, $query->get());

        $query = Category::joinRelationship('parent', fn ($join) => $join->as('p')->orOn('categories.title', '=', 'categories.id'));
        $this->assertQueryContains('or categories.title = p.id', $query->toSql());
    }
}
