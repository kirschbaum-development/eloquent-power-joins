<?php

namespace Kirschbaum\PowerJoins\Tests;

use Closure;
use Kirschbaum\PowerJoins\PowerJoinClause;
use Kirschbaum\PowerJoins\Tests\Models\Category;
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
            'whereRaw' => [fn ($query) => $query->whereRaw("posts.slug <> 'a?' and posts.slug = ?", ['b'])],
            'whereNot' => [fn ($query) => $query->whereNot('slug', 'a')],
            'whereAny' => [fn ($query) => $query->whereAny(['slug', 'title'], 'a')],
            'whereDate' => [fn ($query) => $query->whereDate('created_at', '2026-01-02')],
            'whereHas' => [fn ($query) => $query->whereHas('comments')],
            'a closure' => [fn ($query) => $query->where(fn ($query) => $query->whereIn('slug', ['a'])->orWhere(fn ($query) => $query->whereNotNull('posts.title')->where('category_id', 3)))],
            'an ambiguous column' => [fn ($query) => $query->where('created_at', '>', '2026-01-02')],
            'many conditions' => [fn ($query) => $query->whereIn('category_id', [1, 2, 3])->whereBetween('category_id', [2, 3])->where('slug', 'b')->whereRaw('posts.title = ?', ['b'])],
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
        $this->assertEqualsCanonicalizing($expected, User::joinRelationship('postsWithConditions')->pluck('users.id')->all());
        $this->assertEqualsCanonicalizing($expected, User::joinRelationshipUsingAlias('postsWithConditions')->pluck('users.id')->all());
        $this->assertEqualsCanonicalizing($expected, User::powerJoinHas('postsWithConditions')->pluck('users.id')->all());
    }

    /** @test */
    public function test_conditions_are_kept_when_the_alias_is_set_after_them()
    {
        factory(Post::class)->create(['slug' => 'a']);
        $post = factory(Post::class)->create(['slug' => 'b']);

        $query = User::joinRelationship('posts', function (PowerJoinClause $join) {
            $join->whereIn('posts.slug', ['b'])->whereNotNull('posts.title')->where('posts.category_id', '>', 0)->as('p');
        });

        $this->assertQueryContains('and "p"."slug" in (?) and "p"."title" is not null and "p"."category_id" > ?', $query->toSql());
        $this->assertEquals([$post->user_id], $query->pluck('users.id')->all());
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
    public function test_conditions_on_both_tables_of_has_many_through()
    {
        Category::resolveRelationUsing('approvedComments', fn (Category $category) => $category
            ->hasManyThrough(Comment::class, Post::class)
            ->where('posts.published', true)
            ->where('comments.approved', true));

        foreach ([[true, true], [true, false], [false, true]] as [$published, $approved]) {
            factory(Comment::class)->create([
                'post_id' => factory(Post::class)->create(['published' => $published])->id,
                'approved' => $approved,
            ]);
        }

        $query = Category::joinRelationship('approvedComments');
        $expected = Category::whereHas('approvedComments')->pluck('id')->all();

        $this->assertCount(1, $expected);
        $this->assertQueryContains('and "posts"."deleted_at" is null and "posts"."published" = ? inner join "comments" on "comments"."post_id" = "posts"."id" and "comments"."approved" = ?', $query->toSql());
        $this->assertEqualsCanonicalizing($expected, $query->pluck('categories.id')->all());
        $this->assertEqualsCanonicalizing($expected, Category::joinRelationshipUsingAlias('approvedComments')->pluck('categories.id')->all());
        $this->assertEqualsCanonicalizing($expected, Category::powerJoinHas('approvedComments')->pluck('categories.id')->all());
    }
}
