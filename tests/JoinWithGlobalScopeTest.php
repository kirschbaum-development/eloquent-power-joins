<?php

namespace Kirschbaum\PowerJoins\Tests;

use Closure;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
                    fn ($query) => $query->from('comments')->whereColumn('comments.post_id', 'posts.id')
                ));
            }
        };
        User::resolveRelationUsing('scopedPosts', fn (User $user) => $user->hasMany($post::class, 'user_id'));

        $author = factory(User::class)->create();
        [$matching, $notEdited, $notCommented] = factory(Post::class, 3)->create(['user_id' => $author->id, 'created_at' => '2024-01-01', 'updated_at' => '2024-01-02']);
        Post::whereKey($notEdited->id)->toBase()->update(['updated_at' => '2024-01-01']);
        factory(Comment::class)->create(['post_id' => $matching->id]);
        factory(Comment::class)->create(['post_id' => $notEdited->id]);

        $this->assertEquals([$matching->id], $prepare(User::query())->joinRelationship('scopedPosts', $callback)->distinct()->pluck('p.id')->all());
    }

    public static function scopesThatTellTheTablesApart(): array
    {
        return [
            'comparison with the alias' => [
                fn ($query) => $query->whereColumn('posts.id', '<', $query->qualifyColumn('id')),
            ],
            'comparison with the alias in a subquery' => [
                fn ($query) => $query->whereExists(
                    fn ($subquery) => $subquery->from('users as authors')->whereColumn('posts.id', '<', $query->qualifyColumn('id'))
                ),
            ],
        ];
    }

    /** @test */
    #[DataProvider('scopesThatTellTheTablesApart')]
    public function test_global_scopes_can_compare_the_joined_table_with_the_other_one(Closure $scope)
    {
        $post = new class extends Post {
            protected $table = 'posts';
        };
        $post::addGlobalScope('later', $scope);
        User::resolveRelationUsing('scopedPosts', fn (User $user) => $user->hasMany($post::class, 'user_id'));

        [, $later] = factory(Post::class, 2)->create(['user_id' => factory(User::class)->create()->id]);

        $query = User::crossJoin('posts')->joinRelationship('scopedPosts', fn ($join) => $join->as('p')->withGlobalScopes());

        $this->assertEquals([$later->id], $query->distinct()->pluck('p.id')->all());
    }
}
