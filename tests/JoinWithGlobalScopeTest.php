<?php

namespace Kirschbaum\PowerJoins\Tests;

use Closure;
use Illuminate\Database\Eloquent\Relations\HasMany;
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
}
