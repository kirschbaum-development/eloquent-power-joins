<?php

namespace Kirschbaum\PowerJoins\Tests;

use Exception;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Kirschbaum\PowerJoins\PowerJoinClause;
use Kirschbaum\PowerJoins\Tests\Models\Category;
use Kirschbaum\PowerJoins\Tests\Models\Comment;
use Kirschbaum\PowerJoins\Tests\Models\Group;
use Kirschbaum\PowerJoins\Tests\Models\Image;
use Kirschbaum\PowerJoins\Tests\Models\Post;
use Kirschbaum\PowerJoins\Tests\Models\Tag;
use Kirschbaum\PowerJoins\Tests\Models\User;
use Kirschbaum\PowerJoins\Tests\Models\UserProfile;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;

class JoinRelationshipTest extends TestCase
{
    /** @test */
    public function test_join_first_level_relationship()
    {
        $query = User::query()->joinRelationship('posts')->toSql();

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );
    }

    /** @test */
    public function test_left_join_first_level_relationship()
    {
        $query = User::query()->leftJoinRelationship('posts')->toSql();

        $this->assertQueryContains(
            'left join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );
    }

    /** @test */
    public function test_right_join_first_level_relationship()
    {
        $query = User::query()->rightJoinRelationship('posts')->toSql();

        $this->assertQueryContains(
            'right join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );
    }

    /** @test */
    public function test_join_second_level_relationship()
    {
        $query = User::query()->joinRelationship('posts.comments')->toSql();

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'inner join "comments" on "comments"."post_id" = "posts"."id"',
            $query
        );
    }

    /** @test */
    public function test_left_join_second_level_relationship()
    {
        $query = User::query()->leftJoinRelationship('posts.comments')->toSql();

        $this->assertQueryContains(
            'left join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'left join "comments" on "comments"."post_id" = "posts"."id"',
            $query
        );
    }

    /** @test */
    public function test_right_join_second_level_relationship()
    {
        $query = User::query()->rightJoinRelationship('posts.comments')->toSql();

        $this->assertQueryContains(
            'right join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'right join "comments" on "comments"."post_id" = "posts"."id"',
            $query
        );
    }

    /** @test */
    public function test_join_morph_relationship()
    {
        factory(Image::class, 5)->state('owner:post')->create();

        $query = Post::query()->joinRelationship('images')->toSql();
        $posts = Post::query()->joinRelationship('images')->get();

        $this->assertCount(5, $posts);
        $this->assertQueryContains(
            'inner join "images" on "images"."imageable_id" = "posts"."id" and "images"."imageable_type" = ?',
            $query
        );
    }

    /** @test */
    public function test_join_morph_nested_relationship()
    {
        $query = User::query()->joinRelationship('posts.images')->toSql();

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'inner join "images" on "images"."imageable_id" = "posts"."id" and "images"."imageable_type" = ?',
            $query
        );
    }

    /** @test */
    public function test_apply_condition_to_join()
    {
        $queryBuilder = User::query()->joinRelationship('posts', function ($join) {
            $join->where('posts.published', true);
        });

        $query = $queryBuilder->toSql();

        // running to make sure it doesn't throw any exceptions
        $queryBuilder->get();

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'and "posts"."published" = ?',
            $query
        );
    }

    /** @test */
    public function test_apply_condition_to_join_using_related_model_scopes()
    {
        $queryBuilder = User::query()->joinRelationship('posts', function ($join) {
            // published() is an scope in the Post model
            // how awesome is that?
            $join->published();
        });

        $query = $queryBuilder->toSql();

        // running to make sure it doesn't throw any exceptions
        $queryBuilder->get();

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'and "posts"."published" = ?',
            $query
        );
    }

    /** @test */
    public function test_apply_condition_to_join_using_custom_eloquent_builder_model_method()
    {
        $queryBuilder = User::query()->joinRelationship('posts', function ($join) {
            // whereReviewed() is an method of the custom in the PostBuilder builder in the Post model
            $join->whereReviewed();
        });

        $query = $queryBuilder->toSql();

        // running to make sure it doesn't throw any exceptions
        $queryBuilder->get();

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'and "reviewed" = ?',
            $query
        );
    }

    /** @test */
    public function test_apply_condition_to_nested_joins()
    {
        $queryBuilder = User::query()->joinRelationship('posts.comments', [
            'posts' => function ($join) {
                $join->where('posts.published', true);
            },
            'comments' => function ($join) {
                $join->where('comments.approved', true);
            },
        ]);
        $query = $queryBuilder->toSql();

        // running to make sure it doesn't throw any exceptions
        $queryBuilder->get();

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'and "posts"."published" = ?',
            $query
        );

        $this->assertQueryContains(
            'inner join "comments" on "comments"."post_id" = "posts"."id"',
            $query
        );

        $this->assertQueryContains(
            'and "comments"."approved" = ?',
            $query
        );
    }

    /** @test */
    public function test_join_belongs_to_many()
    {
        $query = User::query()->joinRelationship('groups')->toSql();

        $this->assertQueryContains(
            'inner join "group_members" on "group_members"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'inner join "groups" on "groups"."id" = "group_members"."group_id"',
            $query
        );
    }

    /** @test */
    public function test_join_belongs_to_many_with_callback()
    {
        $query = User::query()->joinRelationship('groups', [
            'groups' => function ($join) {
                $join->where('groups.name', 'Test');
            },
        ])->toSql();

        $this->assertQueryContains(
            'inner join "group_members" on "group_members"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'inner join "groups" on "groups"."id" = "group_members"."group_id" and "groups"."name" = ?',
            $query
        );
    }

    /** @test */
    public function test_it_doesnt_join_the_same_relationship_twice()
    {
        $query = User::query()
            ->select('users.*')
            ->joinRelationship('posts')
            ->joinRelationship('posts')
            ->toSql();

        // making sure it doesn't throw any errors
        User::query()
            ->select('users.*')
            ->joinRelationship('posts')
            ->joinRelationship('posts')
            ->get();

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query,
            message: 'It should only make 1 join with the posts table',
            times: 1,
        );
    }

    /** @test */
    public function test_it_doesnt_join_the_same_relationship_twice_with_nested()
    {
        $query = User::query()
            ->select('users.*')
            ->joinRelationship('posts')
            ->joinRelationship('posts.comments')
            ->joinRelationship('posts.images')
            ->toSql();

        // making sure it doesn't throw any errors
        User::query()->select('users.*')
            ->joinRelationship('posts')
            ->joinRelationship('posts.comments')
            ->joinRelationship('posts.images')
            ->get();

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query,
            message: 'It should only make 1 join with the posts table',
            times: 1,
        );

        $this->assertQueryContains(
            'inner join "comments" on "comments"."post_id" = "posts"."id"',
            $query
        );

        $this->assertQueryContains(
            'inner join "images" on "images"."imageable_id" = "posts"."id" and "images"."imageable_type" = ?',
            $query
        );
    }

    /** @test */
    public function test_it_doesnt_join_the_same_relationship_twice_with_complex_nested()
    {
        $query = User::query()
            ->select('users.*')
            ->leftJoinRelationship('posts')
            ->rightJoinRelationship('posts.comments')
            ->leftJoinRelationship('posts.images')
            ->joinRelationship('posts.category')
            ->leftJoinRelationship('posts.category.parent', [
                'parent' => function ($join) {
                    $join->as('category_parent');
                },
            ])
            ->toSql();

        // making sure it doesn't throw any errors
        User::query()
            ->select('users.*')
            ->leftJoinRelationship('posts.comments')
            ->leftJoinRelationship('posts.images')
            ->leftJoinRelationship('posts.category')
            ->leftJoinRelationship('posts.category.parent', [
                'parent' => function ($join) {
                    $join->as('category_parent');
                },
            ])->get();

        $this->assertQueryContains(
            'left join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'left join "posts" on "posts"."user_id" = "users"."id"',
            $query,
            message: 'It should only make 1 join with the posts table',
            times: 1,
        );

        $this->assertQueryContains(
            'right join "comments" on "comments"."post_id" = "posts"."id"',
            $query
        );

        $this->assertQueryContains(
            'left join "images" on "images"."imageable_id" = "posts"."id" and "images"."imageable_type" = ?',
            $query
        );

        $this->assertQueryContains(
            'inner join "categories" on "posts"."category_id" = "categories"."id"',
            $query
        );

        $this->assertQueryContains(
            'left join "categories" as "category_parent" on "categories"."parent_id" = "category_parent"."id"',
            $query
        );
    }

    /** @test */
    public function test_it_runs_same_relationship_twice_if_defined_in_different_places()
    {
        $query = User::query()
            ->joinRelationship('comments')
            ->joinRelationship('posts.comments', [
                'comments' => function ($join) {
                    $join->as('post_comments');
                },
            ])
            ->toSql();

        User::query()
            ->joinRelationship('comments')
            ->joinRelationship('posts.comments', [
                'comments' => function ($join) {
                    $join->as('post_comments');
                },
            ])
            ->get();

        $this->assertQueryContains(
            'inner join "comments" on "comments"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'inner join "comments" as "post_comments" on "post_comments"."post_id" = "posts"."id"',
            $query
        );
    }

    /** @test */
    public function test_it_join_belongs_to_relationship()
    {
        $posts = factory(Post::class)->times(2)->create();

        $queriesPosts = Post::query()
            ->select('posts.id', 'users.name')
            ->joinRelationship('user')
            ->get();

        $this->assertCount(2, $queriesPosts);
        $this->assertEquals($posts->get(0)->user->name, $queriesPosts->get(0)->name);
        $this->assertEquals($posts->get(1)->user->name, $queriesPosts->get(1)->name);
    }

    /** @test */
    public function test_it_join_nested_belongs_to_relationship()
    {
        [$comment1, $comment2, $comment3] = factory(Comment::class, 3)->create();

        // deleting this user, which will make the user soft deleted
        // this should make the user NOT come in the query, since we are INNER JOINING
        $comment3->post->user->delete();

        $comments = Comment::query()
            ->select('posts.title', 'users.name')
            ->joinRelationship('post.user')
            ->get();

        $this->assertCount(2, $comments);
        $this->assertEquals($comment1->post->user->name, $comments->get(0)->name);
        $this->assertEquals($comment2->post->user->name, $comments->get(1)->name);
    }

    /** @test */
    public function test_join_model_with_soft_deletes()
    {
        $query = UserProfile::query()->joinRelationship('user')->toSql();

        $this->assertQueryContains(
            'inner join "users" on "user_profiles"."user_id" = "users"."id" and "users"."deleted_at" is null',
            $query
        );
    }

    /** @test */
    public function test_join_model_has_one_with_alias_and_select()
    {
        $profile = factory(UserProfile::class)->create();

        $user = User::query()
            ->select('profile.city')
            ->leftJoinRelationship('profile', function ($join) {
                $join->as('profile');
            })
            ->first();

        $this->assertEquals($profile->city, $user->city);
    }

    /** @test */
    public function test_join_with_alias_using_alias_as_string()
    {
        $innerJoinQuery = User::query()->select('profile.city')->joinRelationship('profile', 'p')->toSql();
        $leftJoinQuery = User::query()->select('profile.city')->leftJoinRelationship('profile', 'p')->toSql();

        $this->assertQueryContains('inner join "user_profiles" as "p"', $innerJoinQuery);
        $this->assertQueryContains('left join "user_profiles" as "p"', $leftJoinQuery);
    }

    /** @test */
    public function test_it_automatically_includes_select_statement_if_not_defined()
    {
        $query = User::joinRelationship('posts')->toSql();

        $this->assertQueryContains(
            'select "users".* from "users"',
            $query
        );

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );
    }

    /** @test */
    public function test_it_does_notautomatically_includes_select_statement_if_already_defined()
    {
        $query = User::select('users.id')->joinRelationship('posts')->toSql();

        $this->assertStringNotContainsString(
            'select "users".* from "users"',
            $query
        );

        $this->assertQueryContains(
            'select "users"."id" from "users"',
            $query
        );

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );
    }

    /** @test */
    public function test_join_relationship_respects_columns_defined_in_first()
    {
        $user = factory(User::class)->create();
        factory(Post::class)->create([
            'user_id' => $user->id,
            'title' => 'Power Joins',
        ]);

        DB::enableQueryLog();
        DB::flushQueryLog();

        User::query()
            ->joinRelationship('posts')
            ->first(['posts.title as post_title']);

        $query = collect(DB::getQueryLog())->last()['query'];

        $this->assertQueryContains(
            'select "posts"."title" as "post_title"',
            $query
        );

        $this->assertQueryNotContains(
            'select "users".* from "users"',
            $query
        );
    }

    /** @test */
    public function test_join_relationship_respects_explicit_select_star()
    {
        $query = User::query()
            ->select('*')
            ->joinRelationship('posts')
            ->toSql();

        $this->assertQueryContains(
            'select * from "users"',
            $query
        );
    }

    /** @test */
    public function test_join_has_many_through_relationship()
    {
        // just making sure it runs fine
        User::joinRelationship('commentsThroughPosts')->get();

        $query = User::joinRelationship('commentsThroughPosts')->toSql();

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $query
        );

        $this->assertQueryContains(
            'inner join "comments" on "comments"."post_id" = "posts"."id"',
            $query
        );
    }

    /** @test */
    public function test_join_has_many_through_relationship_with_alias()
    {
        $query = User::joinRelationship('commentsThroughPosts.user', [
            'commentsThroughPosts' => [
                'posts' => fn ($join) => $join->as('posts_alias'),
                'comments' => fn ($join) => $join->as('comments_alias'),
            ],
        ])->toSql();

        $this->assertQueryContains(
            'inner join "posts" as "posts_alias"',
            $query
        );

        $this->assertQueryContains(
            'inner join "comments" as "comments_alias"',
            $query
        );
    }

    /** @test */
    public function test_join_belongs_to_many_relationship_with_alias()
    {
        $query = Group::joinRelationship('posts.user', [
            'posts' => [
                'posts' => fn ($join) => $join->as('posts_alias'),
                'post_groups' => fn ($join) => $join->as('post_groups_alias'),
            ],
        ])->toSql();

        $this->assertQueryContains(
            'inner join "posts" as "posts_alias"',
            $query
        );

        $this->assertQueryContains(
            'inner join "post_groups" as "post_groups_alias"',
            $query
        );
    }

    /** @test */
    public function test_join_belongs_to_many_with_alias()
    {
        $query = Group::joinRelationship('posts', [
            'posts' => [
                'posts' => fn ($join) => $join->as('posts_alias'),
                'post_groups' => fn ($join) => $join->as('post_groups_not_nested'),
            ],
        ])->toSql();

        $this->assertQueryContains(
            'inner join "posts" as "posts_alias"',
            $query
        );

        $this->assertQueryContains(
            'inner join "post_groups" as "post_groups_not_nested"',
            $query
        );
    }

    /** @test */
    public function test_it_joins_different_tables_with_same_relationship_name()
    {
        $query = Post::query()
            ->joinRelationship('translations')
            ->joinRelationship('images.translations')
            ->toSql();

        $this->assertQueryContains(
            'inner join "post_translations" on "post_translations"."post_id" = "posts"."id"',
            $query
        );

        $this->assertQueryContains(
            'inner join "image_translations" on "image_translations"."image_id" = "images"."id"',
            $query
        );
    }

    /** @test */
    public function test_passing_where_closure_inside_join_callback()
    {
        $query = Post::query()
            ->joinRelationship('category', function ($join) {
                $join->as('category_alias')
                    ->where(function ($query) {
                        $query->whereNull('category_alias.parent_id')
                            ->orWhere('category_alias.parent_id', 3);
                    });
            });

        $sql = $query->toSql();

        // executing to make sure it does not throw exceptions
        $query->get();

        $this->assertQueryContains(
            'inner join "categories" as "category_alias" on "posts"."category_id" = "category_alias"."id" and ("category_alias"."parent_id" is null or "category_alias"."parent_id" = ?)',
            $sql
        );
    }

    /** @test */
    public function test_nested_join_with_aliases()
    {
        $query = Post::query()
            ->where('posts.id', '>', 10)
            ->joinRelationship('category.parent', [
                'category' => fn ($join) => $join->as('category_alias'),
                'parent' => fn ($join) => $join->as('parent_alias'),
            ])
            ->get();

        // if it does not throw any exceptions, we are good
        $this->assertTrue(true);
    }

    /** @test */
    public function test_join_same_relationship_using_named_alias()
    {
        $query = Post::query()
            ->where('posts.id', '>', 10)
            ->joinRelationship('category', function ($join) {
                $join->as('category_1');
            })
            ->joinRelationship('category', function ($join) {
                $join->as('category_2');
            })
            ->toSql();

        $this->assertQueryContains('inner join "categories" as "category_1" on "posts"."category_id" = "category_1"."id"', $query);
        $this->assertQueryContains('inner join "categories" as "category_2" on "posts"."category_id" = "category_2"."id"', $query);
    }

    /** @test */
    public function test_join_same_nested_relationship_using_named_alias()
    {
        $this->markTestSkipped('Still to implement this using the array syntax');

        $query = Post::query()
            ->where('posts.id', '>', 10)
            ->joinRelationship('category.parent', [
                'category' => fn ($join) => $join->as('category_alias_1'),
                'parent' => fn ($join) => $join->as('parent_alias_1'),
            ])
            ->joinRelationship('category.parent', [
                'category' => fn ($join) => $join->as('category_alias_2'),
                'parent' => fn ($join) => $join->as('parent_alias_2'),
            ])
            ->toSql();

        $this->assertQueryContains('inner join "categories" as "category_alias_1" on "posts"."category_id" = "category_alias_1"."id"', $query);
        $this->assertQueryContains('inner join "categories" as "category_alias_2" on "posts"."category_id" = "category_alias_2"."id"', $query);
    }

    public function test_union_query()
    {
        $query1 = User::joinRelationship('posts');
        $query2 = User::joinRelationship('posts.comments');

        $sql = $query1->union($query2)->toSql();

        // making sure it doesn't trigger any exceptions
        $query1->union($query2)->get();

        $this->assertQueryContains(
            'inner join "posts" on "posts"."user_id" = "users"."id"',
            $sql
        );

        $this->assertQueryContains(
            'inner join "comments" on "comments"."post_id" = "posts"."id"',
            $sql
        );
    }

    public function test_scope_inside_nested_where()
    {
        Comment::query()->joinRelationship('post', function ($join) {
            $join->where(fn ($query) => $query->published());
        })->get();

        $sql = Comment::query()->joinRelationship('post', function ($join) {
            $join->where(fn ($query) => $query->published());
        })->toSql();

        $this->assertQueryContains(
            'inner join "posts" on "comments"."post_id" = "posts"."id" and "posts"."deleted_at" is null and ("posts"."published" = ?)',
            $sql
        );
    }

    public function test_it_can_type_hint_power_join_clause()
    {
        Comment::query()->joinRelationship('post', function ($join) {
            $join->where(fn (PowerJoinClause $query) => $query->published());
        })->get();

        $sql = Comment::query()->joinRelationship('post', function ($join) {
            $join->where(fn (PowerJoinClause $query) => $query->published());
        })->toSql();

        $this->assertQueryContains(
            'inner join "posts" on "comments"."post_id" = "posts"."id" and "posts"."deleted_at" is null and ("posts"."published" = ?)',
            $sql
        );
    }

    public function test_it_can_alias_belongs_to_many()
    {
        Group::query()->joinRelationship('posts', [
            'posts' => fn ($join) => $join->as('posts_1')->where('id', 2),
            'post_groups' => fn ($join) => $join->as('pivot_posts_1'),
        ])->get();

        $sql = Group::query()->joinRelationship('posts', [
            'posts' => fn ($join) => $join->as('posts_1')->where('id', 2),
            'post_groups' => fn ($join) => $join->as('pivot_posts_1'),
        ])->toSql();

        $this->assertQueryContains(
            'inner join "post_groups" as "pivot_posts_1" on "pivot_posts_1"."group_id" = "groups"."id"',
            $sql
        );

        $this->assertQueryContains(
            'inner join "posts" as "posts_1" on "posts_1"."id" = "pivot_posts_1"."post_id" and "posts_1"."deleted_at" is null and "posts_1"."id" = ?',
            $sql
        );
    }

    public function test_has_one_of_many()
    {
        $post = factory(Post::class)->create();
        $bestComment = factory(Comment::class)->state('approved')->create(['post_id' => $post->id, 'body' => 'best comment', 'votes' => 2]);
        $lastComment = factory(Comment::class)->state('approved')->create(['post_id' => $post->id, 'body' => 'worst comment', 'votes' => 0]);
        $post2 = factory(Post::class)->create();
        $bestComment2 = factory(Comment::class)->state('approved')->create(['post_id' => $post2->id, 'body' => 'best comment 2', 'votes' => 3]);
        $lastComment2 = factory(Comment::class)->state('approved')->create(['post_id' => $post2->id, 'body' => 'worst comment 2', 'votes' => 0]);

        $bestCommentSql = Post::query()
            ->select('posts.*', 'comments.body')
            ->joinRelationship('bestComment')
            ->toSql();

        $bestCommentPost = Post::query()
            ->select('posts.*', 'comments.body')
            ->joinRelationship('bestComment')
            ->first();

        $this->assertQueryContains(
            '"comments"."id" in (select "comments"."id" from "comments" inner join (select max("comments"."id") as "id_aggregate", min("comments"."votes") as "votes_aggregate"',
            $bestCommentSql
        );

        $this->assertEquals($bestComment->body, $bestCommentPost->body);

        $lastCommentSql = Post::query()
            ->select('posts.*', 'comments.body')
            ->joinRelationship('lastComment')
            ->toSql();

        $this->assertQueryContains(
            '"comments"."id" in (select "comments"."id" from "comments" inner join (select MAX("comments"."id") as "id_aggregate", "comments"."post_id"',
            $lastCommentSql
        );

        Post::query()
            ->select('posts.*', 'comments.body')
            ->joinRelationship('lastComment')
            ->inRandomOrder()
            ->get()
            ->each(function (Post $lastCommentPost) use ($post, $post2, $lastComment, $lastComment2) {
                $this->assertEquals(match (true) {
                    $lastCommentPost->is($post) => $lastComment->body,
                    $lastCommentPost->is($post2) => $lastComment2->body,
                }, $lastCommentPost->body);

                $this->assertNotEquals($lastComment->body, $lastComment2->body);
            });
    }

    public function test_has_one_of_many_with_left_joins()
    {
        $post = factory(Post::class)->create();
        factory(Comment::class)->state('approved')->create(['body' => '2 best comment 2', 'votes' => 3]);
        factory(Comment::class)->state('approved')->create(['body' => '2 worst comment 2', 'votes' => 0]);

        $bestCommentSql = Post::query()
            ->select('posts.*', 'comments.body')
            ->leftJoinRelationship('bestComment')
            ->toSql();

        $bestCommentPost = Post::query()
            ->select('posts.*', 'comments.body')
            ->leftJoinRelationship('bestComment')
            ->first();

        $this->assertQueryContains(
            '"comments"."id" in (select "comments"."id" from "comments" inner join (select max("comments"."id") as "id_aggregate", min("comments"."votes") as "votes_aggregate"',
            $bestCommentSql
        );

        $this->assertNotNull($bestCommentPost);
        $this->assertEquals($bestCommentPost->id, $post->id);
        $this->assertNull($bestCommentPost->body);

        $lastCommentSql = Post::query()
            ->select('posts.*', 'comments.body')
            ->leftJoinRelationship('lastComment')
            ->toSql();

        $lastCommentPost = Post::query()
            ->select('posts.*', 'comments.body')
            ->leftJoinRelationship('lastComment')
            ->first();

        $this->assertQueryContains(
            '"comments"."id" in (select "comments"."id" from "comments" inner join (select MAX("comments"."id") as "id_aggregate", "comments"."post_id"',
            $lastCommentSql
        );

        $this->assertNotNull($lastCommentPost);
        $this->assertEquals($lastCommentPost->id, $post->id);
        $this->assertNull($lastCommentPost->body);
    }

    public function test_join_with_clone_does_not_duplicate()
    {
        $query = Post::query();

        $query->leftJoinRelationship('user');

        $clonedSql = $query
            ->clone()
            ->leftJoinRelationship('user')
            ->toSql();

        $sql = $query->toSql();

        $this->assertEquals($clonedSql, $sql);
    }

    public function test_it_doesnt_fail_to_join_the_same_query_repeatedly()
    {
        for ($i = 0; $i < 12; ++$i) {
            try {
                (new Post())->query()
                    ->selectRaw('users.id as user_id')
                    ->joinRelationship('user')
                    ->get();

                $this->assertTrue(true);
            } catch (Exception $e) {
                $this->assertTrue(false, 'If it throws an exceptions, means the already joined checks are failing');
            }
        }
    }

    public function test_join_morph_to_morphable_class()
    {
        $publishedPost = factory(Post::class)->state('published')->create();
        $unpublishedPost = factory(Post::class)->state('unpublished')->create();
        factory(Image::class, 3)->state('owner:post')->create(['imageable_id' => $unpublishedPost->id]);
        factory(Image::class, 2)->state('owner:post')->create(['imageable_id' => $publishedPost->id]);
        factory(Image::class, 4)->state('owner:user')->create();

        $publishedPostImages = Image::query()
            ->joinRelationship('imageable', callback: fn ($join) => $join->published(), morphable: Post::class)
            ->get();

        $postImages = Image::query()
            ->joinRelationship('imageable', morphable: Post::class)
            ->get();

        $sql = Image::query()
            ->joinRelationship('imageable', morphable: Post::class)
            ->toSql();

        $this->assertQueryContains(
            'inner join "posts" on "images"."imageable_id" = "posts"."id" and "images"."imageable_type" = ? and "posts"."deleted_at" is null',
            $sql
        );

        $this->assertCount(5, $postImages);
        $this->assertCount(2, $publishedPostImages);
    }

    public function test_has_one_through()
    {
        $category = factory(Category::class)->create();
        $post = factory(Post::class)->create(['category_id' => $category->id]);
        $comment = factory(Comment::class)->create(['post_id' => $post->id]);

        $query = Comment::query()->joinRelationship('postCategory')->toSql();

        $comments = Comment::query()->joinRelationship('postCategory')->get();

        $this->assertQueryContains(
            'inner join "posts" on "posts"."id" = "comments"."post_id"',
            $query
        );

        $this->assertQueryContains(
            'inner join "categories" on "categories"."id" = "posts"."category_id"',
            $query
        );

        $this->assertCount(1, $comments);
        $this->assertEquals($comments->get(0)->postCategory->id, $category->id);
    }

    /** @test */
    public function test_join_morph_to_nested_morphable_class()
    {
        $post = factory(Post::class)->create();
        factory(Image::class)->state('owner:user')->create(['imageable_id' => $post->id]);

        $nestedUserImages = Post::query()
            ->joinRelationship('images.imageable', joinType: 'leftJoin', morphable: User::class)
            ->get();

        $sql = Post::query()
            ->joinRelationship('images.imageable', joinType: 'leftJoin', morphable: User::class)
            ->toSql();

        $this->assertQueryContains(
            'left join "images" on "images"."imageable_id" = "posts"."id" and "images"."imageable_type" = ? left join "users" on "images"."imageable_id" = "users"."id" and "images"."imageable_type" = ? and "users"."deleted_at" is null ',
            $sql
        );

        $this->assertCount(1, $nestedUserImages);
    }

    /** @test */
    public function test_join_through_morph_to_relationship()
    {
        [$user, $otherUser] = factory(User::class, 2)->create();
        $otherPost = factory(Post::class)->create(['user_id' => $otherUser->id]);
        $post = factory(Post::class)->create(['user_id' => $user->id]);
        $image = factory(Image::class)->state('owner:post')->create(['imageable_id' => $post->id]);
        $otherImage = factory(Image::class)->state('owner:post')->create(['imageable_id' => $otherPost->id]);
        factory(Image::class)->state('owner:user')->create(['imageable_id' => $user->id]);

        $query = Image::query()->joinRelationship('imageable.user', [
            'user' => fn ($join) => $join->where('users.id', $user->id),
        ], morphable: Post::class);

        $this->assertQueryContains('inner join "users" on "posts"."user_id" = "users"."id"', $query->toSql());
        $this->assertEquals([$image->id], $query->pluck('images.id')->all());

        $query = Image::query()->joinRelationship('imageable.user', [
            'imageable' => fn ($join) => $join->as('owner'),
        ], morphable: Post::class);

        $this->assertQueryContains('on "owner"."user_id" = ', $query->toSql());
        $this->assertEqualsCanonicalizing([$image->id, $otherImage->id], $query->pluck('images.id')->all());

        // the callback gets the morphable table, not the table of the morphTo relationship
        $alias = fn ($join) => $join->as("my_{$join->tableName}");

        foreach ([
            Image::joinRelationship('imageable', $alias, morphable: Post::class),
            Image::joinRelationship('imageable.user', ['imageable' => $alias], morphable: Post::class),
        ] as $query) {
            $this->assertEquals([$image->id], $query->where('my_posts.id', $post->id)->pluck('images.id')->all());
        }
    }

    /** @test */
    public function test_join_through_morph_to_relationship_with_aliased_parent()
    {
        [$user, $otherUser] = factory(User::class, 2)->create();
        factory(Post::class)->create(['user_id' => $user->id]);
        $userImage = factory(Image::class)->state('owner:user')->create(['imageable_id' => $user->id]);
        factory(Image::class)->state('owner:user')->create(['imageable_id' => $otherUser->id]);

        $queries = [
            // users is the main table and the morphable table
            User::joinRelationshipUsingAlias('images.imageable.posts', morphable: User::class),
            User::joinRelationship('images.imageable.posts', [
                'images' => fn ($join) => $join->as('i'),
                'imageable' => fn ($join) => $join->as('owner'),
            ], morphable: User::class),
        ];

        foreach ($queries as $query) {
            $this->assertEquals([$user->id], $query->pluck('users.id')->all());
        }

        $query = Image::from('images as i')->joinRelationship('imageable.posts', morphable: User::class);
        $this->assertEquals([$userImage->id], $query->get()->modelKeys());

        // a single morphTo keeps the name of the morphable table
        $query = Image::joinRelationshipUsingAlias('imageable', morphable: User::class)->where('users.id', $user->id);
        $this->assertEquals([$userImage->id], $query->pluck('images.id')->all());
    }

    /** @test */
    public function test_join_morph_to_relationship_with_different_morphable_classes()
    {
        $group = factory(Group::class)->create();
        $user = factory(User::class)->create();
        $user->groups()->attach($group);
        $comment = factory(Comment::class)->create();
        $userImage = factory(Image::class)->state('owner:user')->create(['imageable_id' => $user->id]);
        $postImage = factory(Image::class)->state('owner:post')->create(['imageable_id' => $comment->post_id]);

        $query = Image::leftJoinRelationship('imageable', morphable: Post::class)
            ->leftJoinRelationship('imageable.comments', morphable: Post::class)
            ->leftJoinRelationship('imageable.groups', morphable: User::class);

        $this->assertQueryContains('join "posts"', $query->toSql(), times: 1);
        $this->assertEquals([$userImage->id], $query->clone()->where('groups.id', $group->id)->pluck('images.id')->all());
        $this->assertEquals([$postImage->id], $query->clone()->where('comments.id', $comment->id)->pluck('images.id')->all());

        // morphable classes with the same table need different aliases
        $otherUser = new class extends User {};
        $otherImage = factory(Image::class)->create(['imageable_id' => $user->id, 'imageable_type' => $otherUser->getMorphClass()]);

        $query = Image::leftJoinRelationship('imageable.groups', morphable: User::class)
            ->leftJoinRelationship('imageable.groups', [
                'imageable' => fn ($join) => $join->as('other'),
                'groups' => fn ($join) => $join->as('other_groups'),
            ], morphable: $otherUser::class);

        $this->assertEquals([$userImage->id], $query->clone()->where('groups.id', $group->id)->pluck('images.id')->all());
        $this->assertEquals([$otherImage->id], $query->clone()->where('other_groups.id', $group->id)->pluck('images.id')->all());

        // without them the second join is kept, so the database rejects it instead of using the wrong class
        foreach (['imageable', 'imageable.groups'] as $relation) {
            $query = Image::leftJoinRelationship($relation, morphable: User::class)
                ->leftJoinRelationship($relation, morphable: $otherUser::class);

            $this->assertQueryContains('join "users"', $query->toSql(), times: 2);
        }
    }

    /** @test */
    public function test_join_belongs_to_many_with_closure()
    {
        [$group, $otherGroup] = factory(Group::class, 2)->create();
        $published = factory(Post::class)->state('published')->create();
        $unpublished = factory(Post::class)->state('unpublished')->create();
        $group->posts()->attach($published);
        $otherGroup->posts()->attach($unpublished);

        $closure = fn ($join) => $join->where('posts.published', true);

        $this->assertEquals([$group->id], Group::joinRelationship('posts', $closure)->pluck('groups.id')->all());
        $this->assertEquals([$group->id], Group::joinRelationship('posts.user', ['posts' => $closure])->pluck('groups.id')->all());

        foreach ([
            Group::joinRelationship('posts', 'p')->where('p.published', true),
            Group::joinRelationship('posts', fn ($join) => $join->as('p')->where('published', true)),
            // the pivot table is joined twice, so it needs its own aliases
            Group::joinRelationshipUsingAlias('posts', fn ($join) => $join->as('p')->where('published', true))
                ->joinRelationshipUsingAlias('posts', fn ($join) => $join->as('q')),
            Group::joinRelationship('posts', [$this, 'published']),
            Group::joinRelationship('posts.user', ['posts' => [$this, 'published']]),
        ] as $query) {
            $this->assertEquals([$group->id], $query->pluck('groups.id')->all());
        }
    }

    public function published($join)
    {
        $join->as('p')->where('posts.published', true);
    }

    /** @test */
    public function test_join_morph_to_many_with_closure()
    {
        [$post, $otherPost] = factory(Post::class, 2)->create();
        [$tag, $otherTag] = factory(Tag::class, 2)->create();
        $post->tags()->attach($tag);
        $otherPost->tags()->attach($otherTag);

        $query = Post::joinRelationship('tags', fn ($join) => $join->where('tags.id', $tag->id));

        $this->assertEquals([$post->id], $query->pluck('posts.id')->all());
    }

    /** @test */
    #[TestWith(['closure'])]
    #[TestWith(['alias'])]
    #[TestWith(['array callable'])]
    public function test_nested_join_requires_callbacks_by_relationship(string $type)
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('posts.comments');

        User::joinRelationship('posts.comments', match ($type) {
            'closure' => fn ($join) => $join->where('comments.approved', true),
            'alias' => 'comments_alias',
            'array callable' => [$this, 'published'],
        });
    }

    /** @test */
    public function test_join_relationship_preserves_main_table_alias()
    {
        $query = Post::from('posts as p')
            ->joinRelationship('user')
            ->toSql();

        // The query should preserve the 'p' alias for the posts table
        $this->assertQueryContains(
            'from "posts" as "p"',
            $query
        );

        // The join should reference the alias
        $this->assertQueryContains(
            'inner join "users" on "p"."user_id" = "users"."id"',
            $query
        );
    }

    /** @test */
    public function test_join_relationship_preserves_main_table_alias_with_nested_relationships()
    {
        $query = Post::from('posts as p')
            ->joinRelationship('comments.user')
            ->toSql();

        // The query should preserve the 'p' alias for the posts table
        $this->assertQueryContains(
            'from "posts" as "p"',
            $query
        );

        // The first join should reference the alias
        $this->assertQueryContains(
            'inner join "comments" on "comments"."post_id" = "p"."id"',
            $query
        );

        // The second join should work normally
        $this->assertQueryContains(
            'inner join "users" on "comments"."user_id" = "users"."id"',
            $query
        );
    }

    /** @test */
    public function test_join_relationship_preserves_main_table_alias_when_selecting_columns()
    {
        $query = Post::from('posts as p')
            ->select('p.id', 'p.title')
            ->joinRelationship('user')
            ->where('p.published', true)
            ->toSql();

        // The query should preserve the 'p' alias for the posts table
        $this->assertQueryContains(
            'from "posts" as "p"',
            $query
        );

        // The join should reference the alias
        $this->assertQueryContains(
            'inner join "users" on "p"."user_id" = "users"."id"',
            $query
        );

        // The where clause should work with the alias
        $this->assertQueryContains(
            'where "p"."published" = ?',
            $query
        );
    }

    public static function callbackFormats(): array
    {
        $published = fn ($join) => $join->where('posts.published', true);

        return [
            'relationship name' => [User::class, 'posts', ['posts' => $published]],
            'relationship name different from the table' => [User::class, 'postsWithTrashed', ['postsWithTrashed' => $published]],
            'many to many relationship name' => [Group::class, 'recentPosts', ['recentPosts' => $published]],
            'table name different from the relationship' => [User::class, 'postsWithTrashed', ['posts' => $published]],
            'grouped by relationship' => [Group::class, 'posts', ['posts' => ['posts' => $published]]],
            'full nested path' => [User::class, 'posts.comments', ['posts.comments' => fn ($join) => $join->where('comments.approved', true)]],
            'shared with other joins' => [User::class, 'posts', ['posts' => $published, 'comments' => fn ($join) => $join->where('comments.id', 0)]],
        ];
    }

    /** @test */
    #[DataProvider('callbackFormats')]
    public function test_callback_formats(string $model, string $relationship, array $callback)
    {
        foreach ([true, false] as $matches) {
            $post = factory(Post::class)->create(['published' => $matches]);
            factory(Comment::class)->create(['post_id' => $post->id, 'approved' => $matches]);
            factory(Group::class)->create()->posts()->attach($post, ['assigned_at' => now()]);
        }

        $this->assertCount(1, $model::joinRelationship($relationship, $callback)->get());
        $this->assertCount(1, $model::powerJoinWhereHas($relationship, $callback)->get());
    }

    /** @test */
    public function test_a_second_callback_is_added_to_the_existing_join()
    {
        $user = factory(User::class)->create();
        foreach ([[true, true, 5], [true, false, 5], [false, true, 5], [true, true, 1]] as $index => [$published, $reviewed, $votes]) {
            $post = factory(Post::class)->create(['user_id' => $user->id, 'published' => $published, 'reviewed' => $reviewed]);
            factory(Comment::class)->create(['post_id' => $post->id, 'votes' => $votes, 'body' => "comment {$index}"]);
        }

        // The bindings are different, except the two booleans, so a binding in the wrong position changes the result.
        $query = User::joinSub(Post::where('title', '!=', 'none')->select('user_id')->distinct(), 'authors', 'authors.user_id', '=', 'users.id')
            ->joinRelationship('posts', fn ($join) => $join->where('posts.published', true))
            ->joinRelationship('posts.comments', ['comments' => fn ($join) => $join->where('comments.votes', '>', 2)])
            ->where('users.name', $user->name);
        $clone = $query->clone();

        $query->joinRelationship('posts.comments', [
            'posts' => fn ($join) => $join->where('posts.reviewed', true)->where('posts.title', '!=', 'other'),
            'comments' => fn ($join) => $join->where('comments.votes', '<', 9),
        ])->joinRelationship('posts', ['posts' => fn ($join) => $join->where('posts.slug', '!=', 'third')]);

        $this->assertSame(['none', true, true, 'other', 'third', 2, 9, $user->name], $query->getBindings());
        $this->assertEquals(['comment 0'], $query->pluck('comments.body')->all());
        $this->assertEquals(['comment 0', 'comment 1'], $clone->orderBy('comments.id')->pluck('comments.body')->all());
    }

    /** @test */
    public function test_a_second_callback_with_two_joined_tables()
    {
        [$group, $other] = factory(Group::class, 2)->create();
        [$post, $unpublished] = [factory(Post::class)->create(), factory(Post::class)->state('unpublished')->create()];
        $group->posts()->attach([$post->id, $unpublished->id], ['assigned_at' => now()]);
        $other->posts()->attach([$post->id, $unpublished->id]);

        $query = Group::joinRelationship('posts', fn ($join) => $join->where('posts.published', true))
            ->joinRelationship('posts', ['post_groups' => fn ($join) => $join->where('post_groups.assigned_at', '>', now()->subDay())]);

        $this->assertEquals([$group->id], $query->get()->modelKeys());
    }

    /** @test */
    public function test_a_second_callback_does_not_change_the_comparisons_with_the_parent_table()
    {
        // The parent has a higher parent_id than its own ID, but the child doesn't.
        [$parent, $other] = factory(Category::class, 2)->create();
        $parent->forceFill(['parent_id' => $other->id])->save();
        $child = factory(Category::class)->create(['parent_id' => $parent->id]);
        $query = Category::joinRelationship('children', fn ($join) => $join->as('kid')->whereColumn('categories.id', '<', 'categories.parent_id'));

        foreach (['kid', fn ($join) => $join->as('kid')->on('kid.id', '>', 'categories.id')] as $callback) {
            $this->assertEquals([$child->id], $query->clone()->joinRelationship('children', $callback)->pluck('kid.id')->all());
        }
    }

    /** @test */
    public function test_a_second_callback_uses_the_current_main_table()
    {
        $posts = factory(Post::class, 2)->create(['user_id' => factory(User::class)->create()->id]);

        $query = User::joinRelationship('posts', 'p')
            ->fromRaw('users cross join posts')
            ->joinRelationship('posts', fn ($join) => $join->as('p')->whereColumn('posts.id', '<>', 'p.id'));

        $this->assertEquals($posts->modelKeys(), $query->orderBy('p.id')->pluck('p.id')->all());

        // The callback can't refer to a table that is joined later, so both names are the same table.
        $query = User::joinRelationship('posts', 'p')
            ->joinRelationship('postsWithTrashed')
            ->joinRelationship('posts', fn ($join) => $join->as('p')->whereColumn('posts.id', '<>', 'p.id'));

        $this->assertEmpty($query->pluck('p.id')->all());
    }

    /** @test */
    public function test_a_second_callback_applies_to_every_alternative_of_the_join()
    {
        $post = factory(Post::class)->create(['title' => 'a', 'slug' => 'a']);
        $other = factory(Post::class)->create(['title' => 'b', 'slug' => 'b']);
        $query = fn () => User::whereKey($post->user_id)->joinRelationship('posts', fn ($join) => $join->orWhere('posts.id', $other->id));

        $this->assertCount(2, $query()->get());
        $this->assertEquals([$other->id], $query()->joinRelationship('posts', fn ($join) => $join->where('posts.title', 'b'))->pluck('posts.id')->all());
        $this->assertCount(0, $query()->joinRelationship('posts', fn ($join) => $join->where('posts.title', 'c')->orWhere('posts.title', 'd'))->get());
    }

    /** @test */
    public function test_a_second_callback_does_not_bypass_the_one_of_many_condition()
    {
        $post = factory(Post::class)->create();
        [$old, $last] = factory(Comment::class, 2)->create(['post_id' => $post->id]);

        $query = Post::joinRelationship('lastComment')->joinRelationship('lastComment', fn ($join) => $join->orWhere('comments.id', $old->id));

        $this->assertCount(0, $query->get());
        $this->assertEquals([$last->id], Post::joinRelationship('lastComment', 'c')
            ->joinRelationship('lastComment', fn ($join) => $join->as('c')->whereIn('comments.id', [$old->id, $last->id]))
            ->pluck('c.id')->all());
    }

    /** @test */
    public function test_a_failed_callback_does_not_change_the_query()
    {
        $post = factory(Post::class)->state('published')->create();
        factory(Post::class)->state('unpublished')->create();
        foreach ([$post, factory(Post::class)->create()] as $related) {
            factory(Group::class)->create()->posts()->attach($related);
        }
        $failing = fn ($join) => $join->where('posts.id', 0)->missingScope();
        $published = fn ($join) => $join->where('posts.published', true)->where('posts.id', $post->id);

        foreach ([Group::query(), Group::joinRelationship('posts'), User::query(), User::joinRelationship('posts')] as $query) {
            try {
                $query->joinRelationship('posts', $failing);
                $this->fail('The scope should not exist.');
            } catch (InvalidArgumentException) {
            }

            $this->assertEquals([$post->id], $query->joinRelationship('posts', $published)->pluck('posts.id')->all());
        }
    }

    /** @test */
    public function test_a_failed_nested_join_does_not_change_the_query()
    {
        $comment = factory(Comment::class)->create();
        $user = $comment->post->user;
        $failing = ['posts' => fn ($join) => $join->where('posts.id', 0), 'comments' => fn ($join) => $join->missingScope()];

        foreach (['joinRelationship', 'joinNestedRelationship'] as $method) {
            foreach ([User::query(), User::joinRelationship('posts')] as $query) {
                try {
                    $query->{$method}('posts.comments', $failing);
                    $this->fail('The scope should not exist.');
                } catch (InvalidArgumentException) {
                }

                $this->assertEquals([$user->id], $query->joinRelationship('posts.comments')->get()->modelKeys());
            }
        }
    }

    /** @test */
    public function test_join_nested_relationship_prepares_the_query()
    {
        [$other, $user] = factory(User::class, 2)->create();
        $post = factory(Post::class)->create(['user_id' => $user->id]);
        factory(Comment::class)->create(['post_id' => $post->id, 'user_id' => $other->id]);
        $model = new User();

        foreach (['join' => [$user->id], 'leftJoin' => [$other->id, $user->id]] as $joinType => $ids) {
            $query = $model->newQuery()->joinNestedRelationship('posts.comments', joinType: $joinType);

            $this->assertEquals($ids, $query->orderBy('users.id')->get()->modelKeys());
        }

        $query = $model->newQuery()->joinNestedRelationship('posts.comments', joinType: 'leftJoin');

        $this->assertEquals([$other->id], $query->whereNull('comments.id')->get()->modelKeys());
    }

    /** @test */
    public function test_a_right_join_of_a_one_of_many_relationship_can_be_repeated()
    {
        $post = factory(Post::class)->create();
        [$best] = [factory(Comment::class)->create(['post_id' => $post->id, 'votes' => 5]), factory(Comment::class)->create(['post_id' => $post->id, 'votes' => 1])];
        $query = Post::rightJoinRelationship('bestComment', 'best')->rightJoinRelationship('bestComment', 'best');

        $this->assertEquals([$best->id], $query->pluck('best.id')->all());

        $query->joinRelationship('bestComment', fn ($join) => $join->as('best')->where('best.votes', '<', 5));

        $this->assertEquals([null], $query->pluck('posts.id')->all());
    }

    /** @test */
    public function test_a_second_callback_changes_the_soft_delete_condition()
    {
        [$post, $deleted] = factory(Post::class, 2)->create();
        $deleted->delete();
        $query = User::joinRelationship('posts', fn ($join) => $join->orWhere('posts.id', 0));
        $ids = fn ($callback) => $query->clone()->joinRelationship('posts', $callback)->orderBy('posts.id')->pluck('posts.id')->all();

        $this->assertEquals([$deleted->id], $ids(fn ($join) => $join->onlyTrashed()));
        $this->assertEquals([$post->id, $deleted->id], $ids(fn ($join) => $join->withTrashed()));
        $this->assertEquals([$post->id], $query->pluck('posts.id')->all());
    }

    /** @test */
    public function test_only_trashed_after_with_trashed_filters_the_same_rows_as_in_the_model()
    {
        [$post, $deleted] = factory(Post::class, 2)->create();
        $deleted->delete();

        foreach ([
            fn ($query) => $query->onlyTrashed(),
            fn ($query) => $query->onlyTrashed()->orWhere('posts.id', $post->id),
            fn ($query) => $query->whereNull('posts.deleted_at')->orWhere('posts.id', $deleted->id)->onlyTrashed(),
        ] as $index => $callback) {
            $expected = $callback(Post::withTrashed())->orderBy('posts.id')->pluck('posts.id')->all();
            $query = User::joinRelationship('posts', fn ($join) => $join->withTrashed())->joinRelationship('posts', $callback);

            $this->assertEquals($expected, $query->orderBy('posts.id')->pluck('posts.id')->all(), "Callback {$index}");
        }
    }

    /** @test */
    public function test_a_second_callback_keeps_the_soft_delete_condition_of_the_first_one()
    {
        [$post, $deleted] = factory(Post::class, 2)->create();
        $deleted->delete();

        $query = User::joinRelationship('posts', fn ($join) => $join->whereNull('posts.deleted_at'))
            ->joinRelationship('posts', fn ($join) => $join->withTrashed());

        $this->assertEquals([$post->id], $query->pluck('posts.id')->all());
    }

    /** @test */
    public function test_joining_only_the_pivot_table()
    {
        [$recent, $old] = factory(Group::class, 2)->create();
        $post = factory(Post::class)->create();
        $recent->posts()->attach($post, ['assigned_at' => now()]);
        $old->posts()->attach($post, ['assigned_at' => now()->subYear()]);
        factory(Group::class)->create();
        $assigned = fn ($join) => $join->onlyPivot()->where('post_groups.assigned_at', '>', now()->subDay());

        $query = Group::joinRelationship('posts', fn ($join) => $join->onlyPivot());
        $this->assertQueryNotContains('join "posts"', $query->toSql());
        $this->assertEquals([$recent->id, $old->id], $query->orderBy('groups.id')->get()->modelKeys());

        $this->assertEquals([$recent->id], Group::joinRelationship('posts', $assigned)->get()->modelKeys());
        $this->assertEquals([$recent->id], Group::joinRelationship('posts', ['posts' => $assigned])->get()->modelKeys());
        $this->assertEquals([$recent->id], Group::joinRelationship('posts', ['post_groups' => $assigned])->get()->modelKeys());
        $this->assertEquals([$recent->id], Group::joinRelationship('recentPosts', fn ($join) => $join->onlyPivot())->get()->modelKeys());
        $this->assertCount(3, Group::leftJoinRelationship('posts', fn ($join) => $join->onlyPivot())->get());
        $this->assertEquals([$post->id], Group::joinRelationship('posts', fn ($join) => $assigned($join->as('pg')))->pluck('pg.post_id')->all());
        $this->assertCount(2, Group::joinRelationshipUsingAlias('posts', fn ($join) => $join->onlyPivot())->get());
        $this->assertEquals([$recent->id], Group::joinRelationship('posts', fn ($join) => $join->onlyPivot())->joinRelationship('posts', $assigned)->get()->modelKeys());

        foreach ([$assigned, ['post_groups' => $assigned], fn ($join) => $assigned($join->as('pg'))] as $callback) {
            $query = Group::powerJoinHas('posts', callback: $callback);
            $this->assertQueryNotContains('join "posts"', $query->toSql());
            $this->assertEquals([$recent->id], $query->get()->modelKeys());
        }
    }

    /** @test */
    public function test_joining_the_pivot_table_with_and_without_the_related_table()
    {
        [$group, $other] = factory(Group::class, 2)->create();
        $group->posts()->attach(factory(Post::class)->create(), ['assigned_at' => now()]);
        $other->posts()->attach(factory(Post::class)->create(), ['assigned_at' => now()->subYear()]);
        $assigned = fn ($join) => $join->onlyPivot()->where('post_groups.assigned_at', '>', now()->subDay());

        // The alias of the related table doesn't matter, because the pivot table is the same.
        foreach ([null, 'p'] as $alias) {
            $this->assertEquals([$group->id], Group::joinRelationship('posts', $alias)->joinRelationship('posts', $assigned)->get()->modelKeys());

            try {
                Group::joinRelationship('posts', $assigned)->joinRelationship('posts', $alias);
                $this->fail('The related table is not in the existing join.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('was already joined with onlyPivot()', $exception->getMessage());
            }
        }

        // Another alias of the pivot table is another join.
        $query = Group::joinRelationship('posts', $assigned)->joinRelationship('posts', ['post_groups' => 'pg', 'posts' => 'p']);
        $this->assertCount(3, $query->getQuery()->joins);
        $this->assertEquals([$group->id], $query->get()->modelKeys());
    }

    /** @test */
    public function test_joining_only_the_pivot_table_twice_with_the_same_alias()
    {
        $user = factory(User::class)->create();
        $user->groups()->attach($group = factory(Group::class)->create());
        $post = factory(Post::class)->create(['user_id' => $user->id]);
        $pivot = fn ($join) => $join->onlyPivot()->as('pivot_alias');

        $query = User::joinRelationshipUsingAlias('groups', $pivot)->joinRelationshipUsingAlias('groups', $pivot);
        $this->assertCount(1, $query->getQuery()->joins);
        $this->assertEquals([$group->id], $query->pluck('pivot_alias.group_id')->all());

        $callback = ['user' => 'u', 'groups' => $pivot];
        $query = Post::whereKey($post->id)->joinRelationship('user.groups', $callback)->joinRelationship('user.groups', $callback);
        $this->assertCount(2, $query->getQuery()->joins);
        $this->assertEquals([$group->id], $query->pluck('pivot_alias.group_id')->all());
    }

    /** @test */
    public function test_sorting_needs_the_related_table()
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('onlyPivot()');

        Group::orderByPowerJoins('posts.title', aliases: fn ($join) => $join->onlyPivot());
    }

    /** @test */
    public function test_joining_only_the_pivot_table_of_other_relationships()
    {
        $post = factory(Post::class)->create();
        $post->tags()->attach($tag = factory(Tag::class)->create());
        $comment = factory(Comment::class)->create(['post_id' => $post->id]);
        // The same key in another morph type can't match.
        \DB::table('taggables')->insert(['tag_id' => $tag->id + 1, 'taggable_id' => $post->id, 'taggable_type' => Comment::class]);

        $this->assertEquals([$tag->id], Post::joinRelationship('tags', fn ($join) => $join->onlyPivot())->pluck('taggables.tag_id')->all());
        $this->assertEquals([$tag->id], Comment::whereKey($comment->id)->joinRelationship('post.tags', ['tags' => fn ($join) => $join->onlyPivot()])->pluck('taggables.tag_id')->all());

        [$group, $parent] = factory(Group::class, 2)->create();
        $group->parentGroups()->attach($parent);
        $this->assertEquals([$parent->id], Group::joinRelationship('parentGroups', fn ($join) => $join->onlyPivot())->pluck('group_parent.group_id')->all());
    }

    public static function relationshipsThatNeedTheRelatedTable(): array
    {
        $onlyPivot = fn ($join) => $join->onlyPivot();

        return [
            'not many to many' => [User::class, 'posts', $onlyPivot],
            'through' => [User::class, 'commentsThroughPosts', $onlyPivot],
            'followed by another relationship' => [Group::class, 'posts.comments', ['posts' => $onlyPivot]],
            'conditions on the related table' => [Group::class, 'publishedPosts', $onlyPivot],
        ];
    }

    /** @test */
    #[DataProvider('relationshipsThatNeedTheRelatedTable')]
    public function test_only_pivot_does_not_ignore_the_related_table(string $model, string $relationship, callable|array $callback)
    {
        foreach (['joinRelationship', 'powerJoinWhereHas'] as $method) {
            try {
                $model::$method($relationship, $callback);
                $this->fail("{$method} should not leave out the related table.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('onlyPivot()', $exception->getMessage());
            }
        }
    }

    /** @test */
    public function test_callbacks_for_a_relationship_name_and_its_pivot_table()
    {
        $groups = [];
        foreach ([[true, now()], [true, now()->subDay()], [false, now()]] as [$published, $assignedAt]) {
            $groups[] = $group = factory(Group::class)->create();
            $group->posts()->attach(factory(Post::class)->create(['published' => $published]), ['assigned_at' => $assignedAt]);
        }
        $callback = [
            'recentPosts' => fn ($join) => $join->where('posts.published', true),
            'post_groups' => fn ($join) => $join->where('post_groups.assigned_at', '>', now()->subHour()),
        ];

        $this->assertEquals([$groups[0]->id], Group::joinRelationship('recentPosts', $callback)->get()->modelKeys());
        $this->assertEquals([$groups[0]->id], Group::powerJoinWhereHas('recentPosts', $callback)->get()->modelKeys());
    }

    /** @test */
    public function test_a_failed_join_can_be_repeated()
    {
        $post = factory(Post::class)->create();
        factory(User::class)->create();
        $query = User::query();

        try {
            $query->joinRelationship('posts', fn ($join) => $join->missingScope());
            $this->fail('The scope should not exist.');
        } catch (InvalidArgumentException) {
        }

        $this->assertEquals([$post->user_id], $query->joinRelationship('posts')->get()->modelKeys());
    }

    /** @test */
    public function test_a_model_instance_can_start_many_queries()
    {
        [$user] = factory(User::class, 2)->create();
        factory(Post::class)->create(['user_id' => $user->id]);

        // The first query of a model allocates objects that stay in memory. After it,
        // PHP can give a new query the object ID of the query that was just freed.
        User::query()->joinRelationship('posts')->get();
        gc_collect_cycles();

        $model = new User();

        for ($i = 0; $i < 3; ++$i) {
            $query = $model->newQuery()->joinRelationship('posts');
            $this->assertEquals([$user->id], $query->get()->modelKeys());
            unset($query);
            gc_collect_cycles();
        }
    }

    /** @test */
    public function test_queries_from_the_model_of_another_query_have_their_own_joins()
    {
        [$user] = factory(User::class, 2)->create();
        factory(Comment::class)->create(['post_id' => factory(Post::class)->create(['user_id' => $user->id])->id]);

        $query = User::joinRelationship('posts.comments');
        $clone = $query->clone();

        foreach ([$query, $clone, $clone->clone()] as $original) {
            $other = $original->getModel()->newQuery()->joinRelationship('posts.comments');

            $this->assertEquals([$user->id], $other->get()->modelKeys());
            $this->assertEquals([$user->id], $original->joinRelationship('posts.comments')->get()->modelKeys());
        }
    }
}
