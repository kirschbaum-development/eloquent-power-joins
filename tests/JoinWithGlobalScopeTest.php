<?php

namespace Kirschbaum\PowerJoins\Tests;

use Closure;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Kirschbaum\PowerJoins\Tests\Models\Comment;
use Kirschbaum\PowerJoins\Tests\Models\Post;
use Kirschbaum\PowerJoins\Tests\Models\PostWithClosureGlobalScope;
use Kirschbaum\PowerJoins\Tests\Models\PostWithGlobalScope;
use Kirschbaum\PowerJoins\Tests\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;

class JoinWithGlobalScopeTest extends TestCase
{
    public static function orConditions(): array
    {
        return [
            'before the scopes' => [fn ($join) => $join->where('posts.title', 'a')->orWhere('posts.title', 'b')->withGlobalScopes()],
            'after the scopes' => [fn ($join) => $join->withGlobalScopes()->where('posts.title', 'a')->orWhere('posts.title', 'b')],
            'as an alternative to the relationship' => [fn ($join) => $join->orWhere('posts.id', 0)->withGlobalScopes()],
        ];
    }

    /** @test */
    #[DataProvider('orConditions')]
    public function test_or_conditions_do_not_bypass_the_global_scopes(Closure $callback)
    {
        $user = new class extends User {
            public function posts(): HasMany
            {
                return $this->hasMany(PostWithGlobalScope::class, 'user_id');
            }
        };
        factory(Post::class)->states('unpublished')->create(['title' => 'a']);
        factory(Post::class)->states('unpublished')->create(['title' => 'b']);
        $published = factory(Post::class)->states('published')->create(['title' => 'a']);

        $this->assertEquals([$published->id], $user->query()->joinRelationship('posts', $callback)->pluck('posts.id')->all());
    }

    /** @test */
    public function test_join_with_global_scope_applied()
    {
        $user = new class extends User {
            public function posts(): HasMany
            {
                return $this->hasMany(PostWithGlobalScope::class, 'user_id');
            }
        };

        $this->assertCount(0, $user->query()->joinRelationship('posts', fn ($join) => $join->withGlobalScopes())->get());

        $query = $user->query()->joinRelationship('posts', fn ($join) => $join->withGlobalScopes())->toSql();
        $this->assertQueryContains('"posts"."published" = ?', $query);
    }

    public function test_join_with_closure_global_scope_applied()
    {
        $user = new class extends User {
            public function posts(): HasMany
            {
                return $this->hasMany(PostWithClosureGlobalScope::class, 'user_id');
            }
        };

        $this->assertCount(0, $user->query()->joinRelationship('posts', fn ($join) => $join->withGlobalScopes())->get());

        $query = $user->query()->joinRelationship('posts', fn ($join) => $join->withGlobalScopes())->toSql();
        $this->assertQueryContains('"posts"."published" = ?', $query);
    }

    public static function queriesWithTheTableTwice(): array
    {
        return [
            'in the main query' => [
                fn ($query) => $query->crossJoin('posts'),
                fn ($join) => $join->as('p')->withGlobalScopes(),
            ],
            'in the callback' => [
                fn ($query) => $query,
                fn ($join) => $join->as('p')->withGlobalScopes()->join('posts', 'posts.user_id', '=', 'p.user_id'),
            ],
        ];
    }

    /** @test */
    #[DataProvider('queriesWithTheTableTwice')]
    public function test_global_scopes_filter_the_joined_table_when_the_query_has_it_twice(Closure $prepare, Closure $callback)
    {
        $post = new class extends Post {
            protected $table = 'posts';

            protected static function booted(): void
            {
                static::addGlobalScope('edited', fn ($query) => $query->whereColumn('posts.updated_at', '>', 'posts.created_at'));
                static::addGlobalScope('commented', fn ($query) => $query->whereExists(
                    fn ($subquery) => $subquery->from('comments')
                        ->whereColumn('comments.post_id', $query->qualifyColumn('id'))
                        ->where('posts.published', true)
                ));
            }
        };
        User::resolveRelationUsing('scopedPosts', fn (User $user) => $user->hasMany($post::class, 'user_id'));

        $author = factory(User::class)->create();
        [$matching, $notEdited, $notPublished, $notCommented] = factory(Post::class, 4)->create([
            'user_id' => $author->id, 'published' => true, 'created_at' => '2024-01-01', 'updated_at' => '2024-01-02',
        ]);
        Post::whereKey($notEdited->id)->toBase()->update(['updated_at' => '2024-01-01']);
        Post::whereKey($notPublished->id)->toBase()->update(['published' => false]);
        foreach ([$matching, $notEdited, $notPublished] as $post) {
            factory(Comment::class)->create(['post_id' => $post->id]);
        }

        $this->assertEquals([$matching->id], $prepare(User::query())->joinRelationship('scopedPosts', $callback)->distinct()->pluck('p.id')->all());
    }

    public static function scopesWithSubqueries(): array
    {
        $comments = fn ($query, int $userId) => $query->from('comments')->select('id')->where('user_id', $userId)->whereColumn('comments.post_id', 'posts.id');

        return [
            'join' => [fn ($query) => $query->whereNotExists(
                fn ($query) => $query->from('comments')
                    ->join('users as authors', 'authors.id', '=', 'posts.user_id')
                    ->whereColumn('comments.user_id', 'authors.id')
                    ->whereColumn('comments.post_id', 'posts.id')
            )],
            'union' => [fn ($query) => $query->whereNotExists(
                fn ($query) => $comments($query, 1)->unionAll($comments(DB::query(), 2))
            )],
            'raw condition without the table name' => [fn ($query) => $query->whereNotExists(
                fn ($query) => $query->from('comments')->whereColumn('comments.post_id', 'posts.id')->whereRaw('comments.id > 0')
            )],
            'selected column' => [fn ($query) => $query->whereNotExists(
                fn ($query) => $query->from('comments')->where('comments.post_id', fn ($query) => $query->select('posts.id'))
            )],
            'derived table' => [fn ($query) => $query->whereExists(
                fn ($query) => $query->fromSub(DB::table('posts')->selectRaw('max(id) as id'), 'latest')->whereColumn('latest.id', 'posts.id')
            )],
            'distinct on' => [fn ($query) => $query->whereNotExists(
                fn ($query) => $query->from('comments')->distinct('posts.id')->orderBy('posts.id')->whereColumn('comments.post_id', 'posts.id')
            )],
            'distinct columns that are not compiled' => [fn ($query) => $query->whereNotExists(
                fn ($query) => $query->from('comments')->distinct(DB::raw('posts.id'))->whereColumn('comments.post_id', 'posts.id')
            )],
        ];
    }

    /** @test */
    #[DataProvider('scopesWithSubqueries')]
    public function test_global_scopes_with_subqueries_filter_the_same_rows_as_in_the_model(Closure $scope)
    {
        $unsupported = DB::getDriverName() === 'pgsql' ? 'distinct columns that are not compiled' : 'distinct on';

        if ($this->dataName() === $unsupported) {
            $this->markTestSkipped('Only PostgreSQL compiles the columns of distinct().');
        }

        $post = new class extends Post {
            protected $table = 'posts';
        };
        $post::addGlobalScope('subquery', $scope);
        User::resolveRelationUsing('scopedPosts', fn (User $user) => $user->hasMany($post::class, 'user_id'));

        foreach ([1, 2] as $id) {
            factory(User::class)->create(['id' => $id]);
            $commented = factory(Post::class)->create(['user_id' => $id]);
            factory(Comment::class)->create(['user_id' => $id, 'post_id' => $commented->id]);
        }
        $withoutComments = factory(Post::class)->create(['user_id' => 2]);

        $this->assertEquals([$withoutComments->id], $post->newQuery()->pluck('id')->all());

        foreach ([User::query(), User::crossJoin('posts')] as $query) {
            $query->joinRelationship('scopedPosts', fn ($join) => $join->as('p')->withGlobalScopes());

            $this->assertEquals([$withoutComments->id], $query->distinct()->pluck('p.id')->all());
        }
    }

    public static function scopesWithCompiledSubqueries(): array
    {
        $authors = fn ($query) => $query->from('users')->select('users.id')->whereColumn('users.id', 'posts.user_id');
        $union = fn ($query) => $query->select('comments.id')->where('comments.user_id', User::min('id'))->unionAll(
            User::find(User::max('id'))->comments()->select('comments.id')->whereIn(
                'comments.post_id',
                fn ($query) => $query->from('posts as other')->select('other.id')->whereColumn('other.id', 'posts.id')
            )
        );

        return [
            'whereIn()' => [fn ($query) => $query->whereIn('comments.user_id', $authors)],
            'fromSub()' => [fn ($query) => $query->fromSub(DB::table('comments')->whereColumn('comments.user_id', 'posts.user_id'), 'comments')],
            'joinSub()' => [fn ($query) => $query->joinSub($authors(DB::query()), 'authors', 'authors.id', '=', 'comments.user_id')],
            'raw condition' => [fn ($query) => $query->whereRaw('comments.user_id = posts.user_id')],
            'lateral join' => [fn ($query) => $query->joinLateral($authors(DB::query()), 'authors')->whereColumn('comments.user_id', 'authors.id')],
            'union with a relationship' => [$union],
            'nested union with a relationship' => [fn ($query) => $query->whereExists(
                fn ($query) => $union($query->from('comments')->whereColumn('comments.post_id', 'posts.id'))
            )],
        ];
    }

    /** @test */
    #[DataProvider('scopesWithCompiledSubqueries')]
    public function test_a_global_scope_does_not_mix_two_rows_when_a_part_of_its_subquery_is_compiled(Closure $byAuthor)
    {
        if ($this->dataName() === 'lateral join' && DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite does not have lateral joins.');
        }

        $post = new class extends Post {
            protected $table = 'posts';
        };
        $post::addGlobalScope('withoutAuthorComment', fn ($query) => $query->whereNotExists(
            fn ($query) => $byAuthor($query->from('comments')->whereColumn('comments.post_id', 'posts.id'))
        ));
        User::resolveRelationUsing('scopedPosts', fn (User $user) => $user->hasMany($post::class, 'user_id'));

        foreach (factory(Post::class, 2)->create() as $commented) {
            factory(Comment::class)->create(['user_id' => $commented->user_id, 'post_id' => $commented->id]);
        }

        $query = User::crossJoin('posts')->joinRelationship('scopedPosts', fn ($join) => $join->as('p')->withGlobalScopes());

        $this->assertEmpty($post->newQuery()->pluck('id'));
        $this->assertEmpty($query->pluck('p.id'));
    }

    public static function subqueriesWithUnions(): array
    {
        return [
            'with the alias' => [fn ($query, $union) => $query->from('comments')->unionAll($union)],
            'with the table name' => [fn ($query, $union) => $query->from('comments')->whereRaw('comments.post_id = posts.id')->unionAll($union)],
            'nested' => [fn ($query, $union) => $query->from('comments')->whereRaw('comments.post_id = posts.id')->whereExists(
                fn ($query) => $query->from('comments')->unionAll($union)
            )],
        ];
    }

    /** @test */
    #[DataProvider('subqueriesWithUnions')]
    public function test_a_relationship_in_a_union_applies_its_global_scopes_once(Closure $subquery)
    {
        $calls = 0;
        $comment = new class extends Comment {
            protected $table = 'comments';
        };
        $comment::addGlobalScope('counted', function () use (&$calls) {
            ++$calls;
        });
        $post = new class extends Post {
            protected $table = 'posts';
        };
        $post::addGlobalScope('commented', function ($query) use ($comment, $subquery, &$calls) {
            $comments = (new User())->forceFill(['id' => 1])->hasMany($comment::class, 'user_id');
            $query->whereExists(fn ($query) => $subquery($query, $comments));

            // Laravel applies the scopes to get the bindings of the union.
            $calls = 0;
        });
        User::resolveRelationUsing('scopedPosts', fn (User $user) => $user->hasMany($post::class, 'user_id'));

        User::crossJoin('posts')->joinRelationship('scopedPosts', fn ($join) => $join->as('p')->withGlobalScopes())->get();

        $this->assertSame(1, $calls);
    }

    /** @test */
    public function test_global_scopes_can_join_another_table_with_the_table_name()
    {
        $post = new class extends Post {
            protected $table = 'posts';
        };
        $other = fn ($query) => $query->qualifyColumn('id') === 'posts.id' ? 'other' : 'posts';
        $post::addGlobalScope('others', fn ($query) => $query->join("posts as {$other($query)}", "{$other($query)}.user_id", '=', $query->qualifyColumn('user_id')));
        $post::addGlobalScope('later', fn ($query) => $query->whereColumn("{$other($query)}.id", '<', $query->qualifyColumn('id')));
        User::resolveRelationUsing('scopedPosts', fn (User $user) => $user->hasMany($post::class, 'user_id'));

        [, $later] = factory(Post::class, 2)->create(['user_id' => factory(User::class)->create()->id]);

        $query = User::joinRelationship('scopedPosts', fn ($join) => $join->as('p')->withGlobalScopes());

        $this->assertEquals([$later->id], $query->distinct()->pluck('p.id')->all());
    }

    /** @test */
    public function test_a_global_scope_can_join_raw_sql_with_the_table_name()
    {
        $post = new class extends Post {
            protected $table = 'posts';
        };
        $post::addGlobalScope('allowed', function ($query) {
            $allowed = $query->qualifyColumn('id') === 'posts.id' ? 'allowed' : 'posts';

            // The quote in the comment makes the alias unclear.
            $query->crossJoinSub("select 1 as number /* author's list */", $allowed)->whereColumn("{$allowed}.number", $query->qualifyColumn('id'));
        });
        User::resolveRelationUsing('scopedPosts', fn (User $user) => $user->hasMany($post::class, 'user_id'));

        $query = User::joinRelationship('scopedPosts', fn ($join) => $join->as('p')->withGlobalScopes());

        $this->assertQueryContains('and posts.number = p.id', $query->toSql());
    }
}
