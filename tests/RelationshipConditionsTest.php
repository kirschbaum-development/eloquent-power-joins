<?php

namespace Kirschbaum\PowerJoins\Tests;

use Closure;
use Illuminate\Support\Facades\DB;
use Kirschbaum\PowerJoins\Tests\Models\Comment;
use Kirschbaum\PowerJoins\Tests\Models\Group;
use Kirschbaum\PowerJoins\Tests\Models\Post;
use Kirschbaum\PowerJoins\Tests\Models\Tag;
use Kirschbaum\PowerJoins\Tests\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;

class RelationshipConditionsTest extends TestCase
{
    public static function conditions(): array
    {
        return [
            'whereIn' => [fn ($query) => $query->whereIn('slug', ['a', 'b'])],
            'whereNotIn' => [fn ($query) => $query->whereNotIn('posts.slug', ['a', 'b'])],
            'whereIn with a subquery' => [fn ($query) => $query->whereIn('id', fn ($query) => $query->select('post_id')->from('comments'))],
            'whereBetween' => [fn ($query) => $query->whereBetween('category_id', [2, 3])],
            'whereColumn' => [fn ($query) => $query->whereColumn('slug', 'title')],
            'whereRaw' => [fn ($query) => $query->whereRaw("slug <> 'posts.a?' /* ? */ and slug = ?", ['b'])],
            'whereNot' => [fn ($query) => $query->whereNot('slug', 'a')],
            'whereNot with a closure' => [fn ($query) => $query->whereNot(fn ($query) => $query->where('slug', 'a'))],
            'whereAny' => [fn ($query) => $query->whereAny(['slug', 'title'], 'a')],
            'whereDate' => [fn ($query) => $query->whereDate('created_at', '2026-01-02')],
            'whereHas' => [fn ($query) => $query->whereHas('comments')],
            'a closure' => [fn ($query) => $query->where(fn ($query) => $query->whereIn('slug', ['a'])->orWhere(fn ($query) => $query->whereNotNull('posts.title')->where('category_id', 3)))],
            'an ambiguous column' => [fn ($query) => $query->where('created_at', '>', '2026-01-02')],
            'many conditions' => [fn ($query) => $query->whereIn('category_id', [1, 2, 3])->whereRaw('title = ? /* ? */', ['b'])->whereBetween('category_id', [2, 3])->where('slug', 'b')],
        ];
    }

    /** @test */
    #[DataProvider('conditions')]
    public function test_conditions_of_the_relationship_are_applied(Closure $conditions)
    {
        foreach ([['a', 'a', 1], ['b', 'b', 2], ['b', 'c', 3], ['d', 'a', 3]] as $day => [$slug, $title, $categoryId]) {
            $post = factory(Post::class)->create(['slug' => $slug, 'title' => $title, 'category_id' => $categoryId, 'created_at' => '2026-01-0'.($day + 1)]);
        }

        factory(Comment::class)->create(['post_id' => $post->id, 'user_id' => $post->user_id]);
        User::resolveRelationUsing('postsWithConditions', fn (User $user) => tap($user->hasMany(Post::class), $conditions));

        $expected = User::whereHas('postsWithConditions')->pluck('id')->all();

        $this->assertNotEmpty($expected);
        $this->assertLessThan(4, count($expected));
        $this->assertJoinsMatchWhereHas('postsWithConditions', $expected);
    }

    /** @test */
    public function test_lazy_loading_inside_a_relationship_keeps_its_own_constraints()
    {
        factory(Post::class)->create();
        $post = factory(Post::class)->create()->fresh();

        User::resolveRelationUsing('sameCategory', fn (User $user) => $user->posts()->where('category_id', $post->category->id));

        $this->assertEquals([$post->id], User::joinRelationship('sameCategory')->pluck('posts.id')->all());
        $this->assertEquals($post->category_id, $post->category->id);

        $post->unsetRelation('category');
        $this->assertEquals([$post->id], User::joinRelationship('sameCategory.category')->pluck('posts.id')->all());
    }

    /** @test */
    public function test_or_conditions_cannot_bypass_the_parent_key()
    {
        $post = factory(Post::class)->create(['slug' => 'match']);
        factory(Post::class)->create(['slug' => 'other']);

        User::resolveRelationUsing('matchingPosts', fn (User $user) => $user->posts()->whereIn('slug', ['unused'])->orWhereIn('slug', ['match']));

        $this->assertEquals([$post->user_id], User::joinRelationship('matchingPosts')->pluck('users.id')->all());

        $another = factory(Post::class)->create(['slug' => 'another']);
        User::resolveRelationUsing('matchingPosts', fn (User $user) => $user->posts()->where('slug', 'match')->orWhere('slug', 'another')->published());

        $this->assertEqualsCanonicalizing([$post->id, $another->id], User::joinRelationship('matchingPosts')->pluck('posts.id')->all());
    }

    /** @test */
    public function test_conditions_on_the_foreign_key()
    {
        [$post1, $post2] = factory(Post::class, 2)->create();

        User::resolveRelationUsing('firstUserPosts', fn (User $user) => $user->hasMany(Post::class)->whereIn('posts.user_id', [$post1->user_id]));

        $this->assertJoinsMatchWhereHas('firstUserPosts', [$post1->user_id]);
    }

    /** @test */
    public function test_raw_conditions_are_applied_as_they_are()
    {
        $post = factory(Post::class)->create(['slug' => 'posts.foo']);
        factory(Post::class)->create(['slug' => 'p.foo']);

        User::resolveRelationUsing('fooPosts', fn (User $user) => $user->hasMany(Post::class)->whereRaw("posts.slug = 'posts.foo'"));

        $this->assertQueryContains("and posts.slug = 'posts.foo'", User::joinRelationship('fooPosts')->toSql());
        $this->assertJoinsMatchWhereHas('fooPosts', [$post->user_id]);

        User::resolveRelationUsing('fooPosts', fn (User $user) => $user->hasMany(Post::class)->whereRaw("slug = 'posts.foo'"));

        $this->assertQueryContains("slug = 'posts.foo'", User::joinRelationshipUsingAlias('fooPosts')->toSql());
        $this->assertJoinsMatchWhereHas('fooPosts', [$post->user_id]);
    }

    /** @test */
    public function test_has_with_a_count()
    {
        [$post1, $post2] = factory(Post::class, 2)->create();
        factory(Comment::class, 2)->create(['post_id' => $post1->id]);
        factory(Comment::class)->create(['post_id' => $post2->id]);

        User::resolveRelationUsing('commentedPosts', fn (User $user) => $user->hasMany(Post::class)->whereHas('comments', null, '>=', 2));

        $this->assertJoinsMatchWhereHas('commentedPosts', [$post1->user_id]);
    }

    /** @test */
    public function test_left_join_excludes_unmatched_pivot_rows()
    {
        [$first, $second] = factory(Post::class, 2)->create();
        [$a, $b, $c] = factory(Tag::class, 3)->create();
        $first->tags()->attach([$a->id, $b->id]);
        $second->tags()->attach([$b->id, $c->id]);

        Post::resolveRelationUsing('selectedTags', fn (Post $post) => $post->tags()->wherePivot('tag_id', $a->id));

        $this->assertEquals([$a->id, null], Post::leftJoinRelationship('selectedTags')->orderBy('posts.id')->pluck('tags.id')->all());
        $this->assertEqualsCanonicalizing([$first->id, $second->id], Post::leftJoinRelationshipUsingAlias('selectedTags')->pluck('posts.id')->all());
    }

    /** @test */
    public function test_pivot_expressions_can_reference_the_related_table()
    {
        $post = factory(Post::class)->create();
        $tag = factory(Tag::class)->create();
        $post->tags()->attach($tag);
        Post::resolveRelationUsing('matchingTags', fn (Post $post) => $post->tags()->wherePivot('tag_id', DB::raw('tags.id')));

        $this->assertEquals([$tag->id], Post::joinRelationship('matchingTags')->pluck('tags.id')->all());
    }

    /** @test */
    public function test_pivot_conditions_with_an_alias()
    {
        [$group1, $group2] = factory(Group::class, 2)->create();
        $group1->posts()->attach(factory(Post::class)->create(), ['assigned_at' => now()]);
        $group2->posts()->attach(factory(Post::class)->create(), ['assigned_at' => now()->subWeeks(2)]);

        $this->assertEquals([$group1->id], Group::joinRelationshipUsingAlias('recentPosts')->pluck('groups.id')->all());
    }

    /** @test */
    public function test_conditions_on_the_related_table_of_morph_to_many()
    {
        Post::resolveRelationUsing('phpTags', fn (Post $post) => $post->tags()->where('tags.name', 'php'));

        [$post1, $post2] = factory(Post::class, 2)->create();
        $post1->tags()->attach(factory(Tag::class)->create(['name' => 'php']));
        $post2->tags()->attach(factory(Tag::class)->create(['name' => 'js']));

        $this->assertQueryContains('inner join "tags" on "tags"."id" = "taggables"."tag_id" and "tags"."name" = ?', Post::joinRelationship('phpTags')->toSql());
        $this->assertEquals([$post1->id], Post::joinRelationship('phpTags')->pluck('posts.id')->all());
        $this->assertEquals([$post1->id], Post::joinRelationshipUsingAlias('phpTags')->pluck('posts.id')->all());
        $this->assertEquals([$post1->id], Post::powerJoinHas('phpTags')->pluck('posts.id')->all());
    }

    /** @test */
    public function test_conditions_of_has_many_through()
    {
        $posts = collect([[true, 5, true], [true, 1, true], [false, 5, true], [true, 5, false]])->map(function (array $values) {
            [$published, $votes, $approved] = $values;
            $post = factory(Post::class)->create(['published' => $published]);
            factory(Comment::class)->create(['post_id' => $post->id, 'votes' => $votes, 'approved' => $approved]);

            return $post;
        });

        $through = fn (User $user) => $user->hasManyThrough(Comment::class, Post::class);
        $relationships = [
            'qualified' => [fn (User $user) => $through($user)->where('posts.published', true)->where('comments.votes', '>=', 3)->where('comments.approved', true), [0], true],
            'intermediate' => [fn (User $user) => $through($user)->where('posts.published', true), [0, 1, 3], true],
            'related without a table' => [fn (User $user) => $through($user)->whereIn('votes', [5]), [0, 2, 3], true],
            'intermediate without a table' => [fn (User $user) => $through($user)->where('published', true), [0, 1, 3], true],
            'mixed without a table' => [fn (User $user) => $through($user)->where('published', true)->where('comments.votes', '>=', 3)->where('comments.approved', true), [0], true],
            'raw' => [fn (User $user) => $through($user)->whereRaw('comments.votes >= ? /* threshold? */', [3])->where('posts.published', true)->where('comments.approved', true), [0], false],
        ];

        foreach ($relationships as [$relationship, $expected, $alias]) {
            User::resolveRelationUsing('popularComments', $relationship);

            $this->assertJoinsMatchWhereHas('popularComments', $posts->only($expected)->pluck('user_id')->all(), $alias);
        }

        User::resolveRelationUsing('popularComments', $relationships['qualified'][0]);

        $this->assertQueryContains(
            'inner join "comments" on "comments"."post_id" = "posts"."id" and "posts"."published" = ? and "comments"."votes" >= ?',
            User::joinRelationship('popularComments')->toSql()
        );

        // Conditions on the intermediate table only stay on its join.
        User::resolveRelationUsing('popularComments', $relationships['intermediate'][0]);

        $this->assertQueryContains(
            'and "posts"."deleted_at" is null and "posts"."published" = ? inner join "comments" on "comments"."post_id" = "posts"."id"',
            User::joinRelationship('popularComments')->toSql()
        );
    }

    protected function assertJoinsMatchWhereHas(string $relationship, array $expected, bool $alias = true): void
    {
        $this->assertEqualsCanonicalizing($expected, User::whereHas($relationship)->pluck('id')->all());
        $this->assertEqualsCanonicalizing($expected, User::joinRelationship($relationship)->distinct()->pluck('users.id')->all());
        $this->assertEqualsCanonicalizing($expected, User::powerJoinHas($relationship)->pluck('users.id')->all());

        if ($alias) {
            $this->assertEqualsCanonicalizing($expected, User::joinRelationshipUsingAlias($relationship)->distinct()->pluck('users.id')->all());
        }
    }
}
