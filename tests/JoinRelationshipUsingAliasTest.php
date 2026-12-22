<?php

namespace Kirschbaum\PowerJoins\Tests;

use Kirschbaum\PowerJoins\PowerJoinClause;
use Kirschbaum\PowerJoins\Tests\Models\Category;
use Kirschbaum\PowerJoins\Tests\Models\Comment;
use Kirschbaum\PowerJoins\Tests\Models\Group;
use Kirschbaum\PowerJoins\Tests\Models\Post;
use Kirschbaum\PowerJoins\Tests\Models\User;
use Kirschbaum\PowerJoins\Tests\Models\UserProfile;
use PHPUnit\Framework\Attributes\DataProvider;

class JoinRelationshipUsingAliasTest extends TestCase
{
    /**
     * @test
     */
    public function test_joining_using_auto_generated_alias()
    {
        $category = factory(Category::class)->state('with:parent')->create();
        $post = factory(Post::class)->create(['category_id' => $category->id]);

        $posts = Post::joinRelationshipUsingAlias('category')->get();

        $this->assertCount(1, $posts);
    }

    /**
     * @test
     */
    public function test_joining_using_provided_alias()
    {
        $category = factory(Category::class)->state('with:parent')->create();
        $post = factory(Post::class)->create(['category_id' => $category->id]);

        $sql = Post::joinRelationshipUsingAlias('category', 'my_alias')->toSql();

        $this->assertQueryContains('my_alias', $sql);
    }

    /**
     * @test
     */
    public function test_joining_the_same_table_twice_using_aliases()
    {
        $category = factory(Category::class)->state('with:parent')->create();
        $post = factory(Post::class)->create(['category_id' => $category->id]);
        $posts = Post::joinRelationshipUsingAlias('category.parent')->get();

        $this->assertCount(1, $posts);
    }

    /**
     * @test
     */
    public function test_joining_has_many_to_the_same_table_using_aliases()
    {
        $category = factory(Category::class)->state('with:parent')->create();

        $query = Category::joinRelationship('children', function (PowerJoinClause $join) {
            $join->as('child');
        });

        $this->assertQueryContains(
            'inner join "categories" as "child" on "child"."parent_id" = "categories"."id"',
            $query->toSql()
        );
        $this->assertEquals([$category->parent_id], $query->pluck('categories.id')->all());
        $this->assertEquals([$category->parent_id], Category::joinRelationshipUsingAlias('children')->pluck('categories.id')->all());
    }

    /**
     * @test
     */
    public function test_joining_the_same_table_twice_using_alias_with_join_as()
    {
        $category = factory(Category::class)->state('with:parent')->create();
        $post = factory(Post::class)->create(['category_id' => $category->id]);

        $posts = Post::query()->joinRelationship('category.parent', [
            'parent' => function ($join) {
                $join->as('category_parent');
            },
        ])->get();

        $query = Post::query()->joinRelationship('category.parent', [
            'parent' => function ($join) {
                $join->as('category_parent');
            },
        ])->toSql();

        $this->assertCount(1, $posts);
        $this->assertQueryContains(
            'inner join "categories" as "category_parent" on "categories"."parent_id" = "category_parent"."id"',
            $query
        );
    }

    /**
     * @test
     */
    public function test_alias_for_has_many()
    {
        [$user1, $user2] = factory(User::class, 2)->create();
        $post = factory(Post::class)->create(['user_id' => $user1->id]);

        $users = User::joinRelationshipUsingAlias('posts')->get();
        $query = User::joinRelationshipUsingAlias('posts')->toSql();

        $this->assertCount(1, $users);
        $this->assertEquals($user1->id, $users->first()->id);
        $this->assertQueryContains('"posts" as', $query);
        $this->assertStringNotContainsString('"posts"."user_id"', $query);
    }

    /**
     * @test
     */
    public function test_alias_for_has_many_nested()
    {
        [$user1, $user2] = factory(User::class, 2)->create();
        $post = factory(Post::class)->create(['user_id' => $user1->id]);
        $comment = factory(Comment::class)->create(['post_id' => $post->id]);

        $users = User::joinRelationshipUsingAlias('posts.comments')->get();
        $query = User::joinRelationshipUsingAlias('posts.comments')->toSql();

        $this->assertCount(1, $users);
        $this->assertEquals($user1->id, $users->first()->id);
        $this->assertQueryContains('"posts" as', $query);
        $this->assertQueryContains('"comments" as', $query);
        $this->assertStringNotContainsString('"posts"."user_id"', $query);
        $this->assertStringNotContainsString('"posts"."id"', $query);
        $this->assertStringNotContainsString('"comments"."post_id"', $query);
    }

    /**
     * @test
     */
    public function test_alias_for_belongs_to_many()
    {
        [$user1, $user2] = factory(User::class, 2)->create();
        $group = factory(Group::class)->create();
        $user1->groups()->attach($group);

        $users = User::query()->joinRelationshipUsingAlias('groups')->get();
        $query = User::query()->joinRelationshipUsingAlias('groups')->toSql();

        $this->assertCount(1, $users);
        $this->assertEquals($user1->id, $users->first()->id);
        $this->assertQueryContains('"group_members" as', $query);
        $this->assertQueryContains('"groups" as', $query);
    }

    /**
     * @test
     */
    public function test_alias_for_belongs_to_many_nested()
    {
        [$user1, $user2] = factory(User::class, 2)->create();
        $post = factory(Post::class)->create();
        $group = factory(Group::class)->create();
        $user1->groups()->attach($group);
        $group->posts()->attach($post);

        $query = User::query()->joinRelationshipUsingAlias('groups.posts')->toSql();
        $users = User::query()->joinRelationshipUsingAlias('groups.posts')->get();

        $this->assertCount(1, $users);
        $this->assertEquals($user1->id, $users->first()->id);
        $this->assertQueryContains('"group_members" as', $query);
        $this->assertQueryContains('"groups" as', $query);
        $this->assertQueryContains('"post_groups" as', $query);
        $this->assertQueryContains('"posts" as', $query);
    }

    /**
     * @test
     */
    public function test_alias_for_has_one()
    {
        [$user1, $user2] = factory(User::class, 2)->create();
        $profile = factory(UserProfile::class)->create(['user_id' => $user1->id]);

        $users = User::joinRelationshipUsingAlias('profile')->get();
        $query = User::joinRelationshipUsingAlias('profile')->toSql();

        $this->assertCount(1, $users);
        $this->assertEquals($user1->id, $users->first()->id);
        $this->assertQueryContains('"user_profiles" as', $query);
        $this->assertStringNotContainsString('"user_profiles"."user_id"', $query);
    }

    /**
     * @test
     */
    public function test_alias_for_has_many_through()
    {
        [$user1, $user2] = factory(User::class, 2)->create();
        $post = factory(Post::class)->create(['user_id' => $user1->id]);
        $comment = factory(Comment::class)->create(['post_id' => $post->id]);

        $users = User::joinRelationshipUsingAlias('commentsThroughPosts')->get();
        $query = User::joinRelationshipUsingAlias('commentsThroughPosts')->toSql();

        $this->assertCount(1, $users);
        $this->assertEquals($user1->id, $users->first()->id);
        $this->assertQueryContains('"posts" as', $query);
        $this->assertStringNotContainsString('"posts"."user_id"', $query);
        $this->assertQueryContains('"comments" as', $query);
        $this->assertStringNotContainsString('"comments"."post_id"', $query);
    }

    /**
     * @test
     */
    public function test_joining_the_same_table_twice_with_belongs_to_many()
    {
        $query = User::joinRelationship('groups.parentGroups', [
            'parentGroups' => [
                'groups' => function ($join) {
                    $join->as('groups_2');
                },
            ],
        ])->toSql();

        $this->assertQueryContains('inner join "groups" as "groups_2" on "groups_2"."id" = "group_parent"."group_id"', $query);
    }

    /** @test */
    public function test_joining_deep_relation_using_same_base_table()
    {
        $alias = [
            'posts' => function ($join) {
                $join->as('post_alias');
            },
            'comments' => function ($join) {
                $join->as('comments_alias');
            },
            'category' => function ($join) {
                $join->as('categories_alias');
            },
        ];
        $query = User::joinRelationship('posts.comments', $alias)->joinRelationship('posts.category', $alias);
        $sql = $query->toSql();
        $query->get();

        $this->assertQueryContains('inner join "categories" as "categories_alias" on "post_alias"."category_id" = "categories_alias"."id"', $sql);
    }

    /** @test */
    public function test_joining_deep_many_to_many_relation_using_same_base_table()
    {
        $alias = [
            'groups' => function ($join) {
                $join->as('groups_alias');
            },
            'posts' => [
                'post_groups' => function ($join) {
                    $join->as('post_groups_alias');
                },
                'posts' => function ($join) {
                    $join->as('post_alias');
                },
            ],
        ];
        $query = User::joinRelationship('groups', $alias)->joinRelationship('groups.posts', $alias);
        $sql = $query->toSql();
        $this->assertQueryContains('inner join "posts" as "post_alias" on "post_alias"."id" = "post_groups_alias"."post_id"', $sql);
        $this->assertQueryContains('"post_groups_alias"."group_id" = "groups_alias"."id"', $sql);
        $this->assertQueryContains('join "group_members"', $sql, times: 1);
        $this->assertCount(0, $query->get());
    }

    /** @test */
    public function test_morph_join_using_alias()
    {
        $query = Post::query()
            ->with(['images'])
            ->joinRelationshipUsingAlias('images', 'foo')
            ->toSql();

        Post::query()
            ->with(['images'])
            ->joinRelationshipUsingAlias('images', 'foo')
            ->get();

        $this->assertQueryContains(
            'inner join "images" as "foo" on "foo"."imageable_id" = "posts"."id" and "foo"."imageable_type" = ?',
            $query
        );

        $query = Post::query()
            ->joinRelationship('likes', fn ($join) => $join->as('foo'))
            ->toSql();

        $this->assertQueryContains('inner join likes as foo on foo.likeable_id = posts.id and foo.likeable_type = ? and foo.deleted_at is null', $query);
    }

    /** @test */
    public function test_join_model_with_soft_deletes_using_alias()
    {
        $queryA = UserProfile::query()->joinRelationshipUsingAlias('user', 'user_alias')->toSql();
        $queryB = UserProfile::query()->joinRelationship('user', 'user_alias')->toSql();
        $queryC = UserProfile::query()->joinRelationship(
            'user',
            fn (PowerJoinClause $join) => $join->as('user_alias')
        )->toSql();

        $this->assertQueryContains(
            $expected = 'inner join "users" as "user_alias" on "user_profiles"."user_id" = "user_alias"."id" and "user_alias"."deleted_at" is null',
            $queryA
        );
        $this->assertQueryContains($expected, $queryB);
        $this->assertQueryContains($expected, $queryC);
    }

    /** @test */
    public function test_join_through_model_with_soft_deletes_using_alias()
    {
        // has one through
        $query = Comment::query()->joinRelationship('postCategory', [
            'postCategory' => [
                'posts' => fn ($join) => $join->as('posts_alias'),
            ],
        ])->toSql();

        $this->assertQueryContains(
            $expected = 'select comments.* from comments inner join posts as posts_alias on posts_alias.id = comments.post_id and posts_alias.deleted_at is null inner join categories on categories.id = posts_alias.category_id',
            $query
        );

        // has one through - alias on related
        $query = User::query()->joinRelationship('postsThroughComments', [
            'posts' => fn ($join) => $join->as('post_alias'),
        ])->toSql();

        $this->assertQueryContains(
            $expected = 'select users.* from users inner join comments on comments.user_id = users.id inner join posts as post_alias on post_alias.comment_id = comments.id and post_alias.deleted_at is null where users.deleted_at is null',
            $query
        );

        // has many through
        $query = User::query()->joinRelationship('commentsThroughPosts', [
            'comments' => fn ($join) => $join->as('comments_alias'),
            'posts' => fn ($join) => $join->as('posts_alias'),
        ])->toSql();

        $this->assertQueryContains(
            $expected = 'select "users".* from "users" inner join "posts" as "posts_alias" on "posts_alias"."user_id" = "users"."id" and "posts_alias"."deleted_at" is null inner join "comments" as "comments_alias" on "comments_alias"."post_id" = "posts_alias"."id" where "users"."deleted_at" is null',
            $query
        );

        // ensure for nested relation too
        $query = Post::query()->joinRelationship('lastComment.postCategory', [
            'postCategory' => [
                'posts' => fn ($join) => $join->as('posts_alias'),
            ],
        ])->toSql();

        $this->assertQueryContains(
            $expected = 'select "posts".* from "posts"',
            $query
        );

        $this->assertQueryContains(
            $expected = 'inner join "posts" as "posts_alias" on "posts_alias"."id" = "comments"."post_id" and "posts_alias"."deleted_at"',
            $query
        );

        $this->assertQueryContains(
            $expected = 'inner join "categories" on "categories"."id" = "posts_alias"."category_id"',
            $query
        );
    }

    public function test_join_through_model_twice_using_alias()
    {
        // has many throuh
        $query = Comment::joinRelationship('user.commentsThroughPosts', [
            'user' => fn ($join) => $join->as('users_alias')->withTrashed(),
            'commentsThroughPosts' => [
                'posts' => fn ($join) => $join->as('posts_alias')->withTrashed(),
            ],
        ])->toSql();

        // Expect users_alias.id to be used as the join key
        $this->assertQueryContains(
            'inner join "posts" as "posts_alias" on "posts_alias"."user_id" = "users_alias"."id"',
            $query
        );

        // has one through
        $query = Post::joinRelationship('comments.postCategory', [
            'comments' => fn ($join) => $join->as('comments_alias')->withTrashed(),
            'postCategory' => [
                'posts' => fn ($join) => $join->as('posts_alias')->withTrashed(),
            ],
        ])->toSql();

        // Expect comments_alias.post_id to be used as the join key
        $this->assertQueryContains(
            'inner join "posts" as "posts_alias" on "posts_alias"."id" = "comments_alias"."post_id"',
            $query
        );
    }

    /**
     * @test
     */
    public function test_morph_join_uses_parent_alias_in_on_condition()
    {
        $query = User::joinRelationship('posts.images', [
            'posts' => fn ($join) => $join->as('posts_alias'),
        ])->toSql();

        // The ON condition must reference the alias, not the original table name
        $this->assertQueryContains('imageable_id = posts_alias.id', $query);
        $this->assertStringNotContainsString('imageable_id = posts.id', $query);
    }

    public static function aliasFormats(): array
    {
        $as = fn (string $alias) => fn ($join) => $join->as($alias);

        return [
            'only the related table' => [Group::class, 'posts', ['posts' => $as('p')], 'p.id'],
            'only the pivot table' => [Group::class, 'posts', ['post_groups' => $as('pg')], 'pg.post_id'],
            'only the pivot table of a nested relationship' => [Group::class, 'posts.comments', ['posts' => ['post_groups' => $as('pg')]], 'pg.post_id'],
            'both tables' => [Group::class, 'posts', ['posts' => ['post_groups' => $as('pg'), 'posts' => $as('p')]], 'p.id'],
            'only the intermediate table' => [User::class, 'commentsThroughPosts', $as('p'), 'p.id'],
            'string for the intermediate table' => [User::class, 'commentsThroughPosts', 'p', 'p.id'],
            'only the far table' => [User::class, 'commentsThroughPosts', ['comments' => $as('c')], 'c.post_id'],
            'string in an array' => [User::class, 'posts', ['posts' => 'p'], 'p.id'],
            'string for a table' => [Group::class, 'posts', ['posts' => 'p', 'post_groups' => 'pg'], 'p.id'],
            'string in a nested array' => [User::class, 'posts.comments', ['posts' => 'p', 'comments' => 'count'], 'count.post_id'],
            'name of a function' => [User::class, 'posts', 'count', 'count.id'],
        ];
    }

    /** @test */
    #[DataProvider('aliasFormats')]
    public function test_alias_formats(string $model, string $relationship, callable|array|string $alias, string $column)
    {
        $post = factory(Comment::class)->create()->post;
        $group = factory(Group::class)->create();
        $group->posts()->attach($post);

        $this->assertEquals([$post->id], $model::joinRelationship($relationship, $alias)->pluck($column)->all());
        $this->assertCount(1, $model::joinRelationshipUsingAlias($relationship, $alias)->get());

        $table = strtok($column, '.');
        $query = $model::powerJoinHas($relationship, callback: $alias);
        $this->assertQueryContains(" as {$table} on", $query->toSql());
        $this->assertCount(1, $query->get());
    }

    /** @test */
    public function test_has_one_through_using_an_alias()
    {
        $comment = factory(Comment::class)->create();
        $query = Comment::joinRelationshipUsingAlias('postCategory')->joinRelationshipUsingAlias('postCategory');

        $this->assertEquals([$comment->id], $query->get()->modelKeys());
    }

    /** @test */
    public function test_joining_a_many_to_many_relationship_again_in_a_nested_path()
    {
        $post = factory(Comment::class)->create()->post;
        $group = factory(Group::class)->create();
        $group->posts()->attach($post);

        $query = Group::joinRelationship('posts')->joinRelationship('posts.comments');

        $this->assertQueryContains('join "post_groups"', $query->toSql(), times: 1);
        $this->assertEquals([$group->id], $query->get()->modelKeys());
    }
}
