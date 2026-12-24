<?php

namespace Kirschbaum\PowerJoins\Tests;

use Closure;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Kirschbaum\PowerJoins\Tests\Models\Category;
use Kirschbaum\PowerJoins\Tests\Models\Comment;
use Kirschbaum\PowerJoins\Tests\Models\Group;
use Kirschbaum\PowerJoins\Tests\Models\Image;
use Kirschbaum\PowerJoins\Tests\Models\Post;
use Kirschbaum\PowerJoins\Tests\Models\Tag;
use Kirschbaum\PowerJoins\Tests\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;

class PowerJoinHasTest extends TestCase
{
    /** @test */
    public function test_has_using_joins()
    {
        [$user1, $user2] = factory(User::class)->times(2)->create();
        $posts = factory(Post::class)->create(['user_id' => $user1->id]);

        $this->assertCount(1, User::has('posts')->get());
        $this->assertCount(1, User::powerJoinHas('posts')->get());
    }

    /** @test */
    public function test_has_using_joins_from_query_builder()
    {
        [$user1, $user2] = factory(User::class)->times(2)->create();
        $posts = factory(Post::class)->create(['user_id' => $user1->id]);

        $this->assertCount(1, User::query()->has('posts')->get());
        $this->assertCount(1, User::query()->powerJoinHas('posts')->get());
    }

    /** @test */
    public function test_where_has_using_joins_and_model_scopes()
    {
        [$user1, $user2] = factory(User::class)->times(2)->create();
        $postUser1 = factory(Post::class)->state('published')->create(['user_id' => $user1->id]);
        $postUser2 = factory(Post::class)->state('unpublished')->create(['user_id' => $user2->id]);

        $this->assertCount(1, User::whereHas('posts', function ($query) {
            $query->where('posts.published', true);
        })->get());

        $this->assertCount(1, User::powerJoinWhereHas('posts', function ($join) {
            $join->published();
        })->get());
    }

    /** @test */
    public function test_where_has_from_model_scope()
    {
        [$user1, $user2] = factory(User::class)->times(2)->create();
        $postUser1 = factory(Post::class)->state('published')->create(['user_id' => $user1->id]);
        $postUser2 = factory(Post::class)->state('unpublished')->create(['user_id' => $user2->id]);

        $this->assertCount(1, User::query()->hasPublishedPosts()->get());
    }

    /** @test */
    public function test_has_using_joins_on_belongs_to_many()
    {
        [$user1, $user2] = factory(User::class)->times(2)->create();
        $group = factory(Group::class)->create();
        $user1->groups()->attach($group);

        $this->assertCount(1, User::has('groups')->get());
        $this->assertCount(1, User::powerJoinHas('groups')->get());
    }

    /** @test */
    public function test_has_using_joins_using_different_operators()
    {
        [$user1, $user2] = factory(User::class)->times(2)->create();
        $user1Posts = factory(Post::class)->times(2)->create(['user_id' => $user1->id]);
        $user2Posts = factory(Post::class)->times(3)->create(['user_id' => $user2->id]);

        $this->assertCount(1, User::has('posts', '>=', 3)->get());
        $this->assertCount(1, User::powerJoinHas('posts', '>=', 3)->get());

        $this->assertCount(1, User::has('posts', '>', 2)->get());
        $this->assertCount(1, User::powerJoinHas('posts', '>', 2)->get());

        $this->assertCount(1, User::has('posts', '<=', 2)->get());
        $this->assertCount(1, User::powerJoinHas('posts', '<=', 2)->get());
    }

    /** @test */
    public function test_where_has_using_joins()
    {
        [$user1, $user2] = factory(User::class)->times(2)->create();
        $posts = factory(Post::class)->create(['user_id' => $user1->id]);
        $posts = factory(Post::class)->create(['user_id' => $user2->id]);

        $this->assertCount(1, User::whereHas('posts', function ($builder) use ($user1) {
            $builder->where('posts.user_id', '=', $user1->id);
        })->get());

        $this->assertCount(1, User::powerJoinWhereHas('posts', function ($builder) use ($user1) {
            $builder->where('posts.user_id', '=', $user1->id);
        })->get());
    }

    /** @test */
    public function test_has_with_joins_and_nested_relations()
    {
        [$user1, $user2] = factory(User::class)->times(2)->create();
        $post1 = factory(Post::class)->state('published')->create(['user_id' => $user1->id]);
        $post2 = factory(Post::class)->state('unpublished')->create(['user_id' => $user2->id]);
        $commentsPost1 = factory(Comment::class)->times(2)->create(['post_id' => $post1->id]);
        $commentsPost2 = factory(Comment::class)->times(5)->create(['post_id' => $post2->id]);

        $this->assertCount(2, User::has('posts.comments')->get());
        $this->assertCount(2, User::powerJoinHas('posts.comments')->get());
        $this->assertCount(1, User::powerJoinWhereHas('posts.comments', callback: [
            'posts' => fn ($query) => $query->where('posts.published', true),
        ])->get());

        $this->assertCount(1, User::powerJoinWhereHas('posts.comments', [$this, 'published'])->get());

        // a single callback applies to every relationship
        $tables = [];
        User::powerJoinWhereHas('posts.comments', function ($join) use (&$tables) {
            $tables[] = $join->tableName;
        });
        $this->assertEquals(['posts', 'comments'], $tables);
    }

    /** @test */
    public function test_doesnt_have()
    {
        [$user1, $user2] = factory(User::class)->times(2)->create();
        $post1 = factory(Post::class)->create(['user_id' => $user1->id]);

        $this->assertCount(1, User::doesntHave('posts')->get());
        $this->assertCount(1, User::powerJoinDoesntHave('posts')->get());
    }

    /** @test */
    public function test_where_has_with_joins_on_has_many_through_relationship()
    {
        [$user1, $user2, $user3] = factory(User::class)->times(3)->create();
        $post1 = factory(Post::class)->create(['user_id' => $user1->id]);
        $post2 = factory(Post::class)->create(['user_id' => $user2->id]);
        $post3 = factory(Post::class)->create(['user_id' => $user3->id]);
        $commentsPost1 = factory(Comment::class)->times(2)->create(['post_id' => $post1->id]);
        $commentsPost2 = factory(Comment::class)->times(2)->create(['post_id' => $post2->id]);
        $commentsPost3 = factory(Comment::class)->times(1)->create(['post_id' => $post3->id]);
        $commentsPost1[0]->body = 'a';
        $commentsPost1[1]->body = 'a';
        $commentsPost1[0]->save();
        $commentsPost1[1]->save();
        $commentsPost2[0]->body = 'a';
        $commentsPost2[0]->save();

        $closure = fn ($query) => $query->where('body', 'a');

        $this->assertCount(2, User::whereHas('commentsThroughPosts', $closure)->get());
        $this->assertCount(2, User::powerJoinWhereHas('commentsThroughPosts', ['comments' => $closure])->get());
    }

    /** @test */
    public function test_where_has_with_joins_on_belongs_to_many_relationship()
    {
        [$user1, $user2] = factory(User::class)->times(2)->create();
        $group = factory(Group::class)->create();
        $highAccessLevelGroup = factory(Group::class)->create([
            'access_level' => 999,
        ]);

        $user1->groups()->attach($group);
        $user1->groups()->attach($highAccessLevelGroup);
        $user2->groups()->attach($group);

        $closure = fn ($query) => $query->where('access_level', 999);

        $powerJoinQuery = User::powerJoinWhereHas('groups', [
            'groups' => $closure,
        ]);

        $this->assertCount(1, User::whereHas('groups', $closure)->get());
        $this->assertQueryContains(
            'left join "groups" on "groups"."id" = "group_members"."group_id" and "access_level" = ?',
            $powerJoinQuery->toSql()
        );
        $this->assertCount(1, $powerJoinQuery->get());
    }

    /** @test */
    public function test_where_has_with_joins_and_closure_on_belongs_to_many_relationships()
    {
        [$user1, $user2] = factory(User::class)->times(2)->create();
        [$group1, $group2] = factory(Group::class)->times(2)->create();
        $user1->groups()->attach($group1);
        $user2->groups()->attach($group2);
        $group1->posts()->attach(factory(Post::class)->state('published')->create(['user_id' => $user1->id]));
        $group2->posts()->attach(factory(Post::class)->state('unpublished')->create(['user_id' => $user2->id]));

        $published = fn ($join) => $join->where('posts.published', true);

        $this->assertEquals([$group1->id], Group::powerJoinWhereHas('posts', $published)->pluck('groups.id')->all());
        $this->assertEquals([$group2->id], Group::powerJoinDoesntHave('posts', callback: $published)->pluck('groups.id')->all());
        $this->assertEquals([$user1->id], User::powerJoinWhereHas('groups.posts', ['posts' => $published])->pluck('users.id')->all());

        $this->assertEquals([$group1->id], Group::powerJoinWhereHas('posts', [$this, 'published'])->pluck('groups.id')->all());
        $this->assertEquals([$user2->id], User::powerJoinDoesntHave('groups.posts', callback: ['posts' => $published])->pluck('users.id')->all());

        // the closure only reaches the relationships which are not many to many
        $tag = factory(Tag::class)->create();
        Post::all()->each(fn ($post) => $post->tags()->attach($tag));
        $this->assertEquals([$user1->id], User::powerJoinWhereHas('posts.tags', $published)->pluck('users.id')->all());
        $this->assertEquals([$group1->id], Group::powerJoinWhereHas('posts.user', fn ($join) => $join->where('users.id', $user1->id))->pluck('groups.id')->all());

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('groups.posts');
        User::powerJoinWhereHas('groups.posts', $published);
    }

    public function published($join)
    {
        $join->where('posts.published', true);
    }

    /** @test */
    public function test_where_has_with_joins_and_alias()
    {
        [$parent, $child] = factory(Group::class)->times(2)->create();
        $parent->parentGroups()->attach($child);
        $child->posts()->attach(factory(Post::class)->create());
        // the alias has to be quoted, and joins inside the callback must not affect it
        $alias = function ($join) {
            $join->as('joined-table');
            User::joinRelationship('posts.comments');
        };

        // counts the joined groups, not the groups being queried
        $this->assertEquals([$parent->id], Group::powerJoinWhereHas('parentGroups', $alias)->pluck('groups.id')->all());
        $this->assertEquals([$child->id], Group::powerJoinDoesntHave('parentGroups', callback: $alias)->pluck('groups.id')->all());
        $this->assertEquals([$parent->id], Group::powerJoinWhereHas('parentGroups.posts', ['posts' => $alias, 'parentGroups' => fn ($join) => $join->as('g')])->pluck('groups.id')->all());
        $this->assertEquals([$child->id], Group::powerJoinWhereHas('posts', $alias)->pluck('groups.id')->all());
    }

    public function test_power_join_has_with_morph_to()
    {
        $post = factory(Post::class)->state('published')->create();
        $postImage = factory(Image::class)->state('owner:post')->create(['imageable_id' => $post->id]);
        $user = factory(Post::class)->create();
        $userImage = factory(Image::class)->state('owner:user')->create(['imageable_id' => $user->id]);

        $postImagesQueried = Image::query()
            ->powerJoinHas('imageable', morphable: Post::class)
            ->get();

        $userImagesQueried = Image::query()
            ->powerJoinHas('imageable', morphable: User::class, callback: fn ($query) => $query->as('owner'))
            ->get();

        $this->assertCount(1, $postImagesQueried);
        $this->assertCount(1, Image::powerJoinHas('imageable', morphable: Post::class, callback: fn ($query) => $query->where('posts.published', true))->get());
        $this->assertCount(0, Image::powerJoinHas('imageable', morphable: Post::class, callback: fn ($query) => $query->where('posts.published', false))->get());
        $this->assertCount(0, Image::powerJoinHas('imageable', count: 2, morphable: Post::class)->get());
        $this->assertTrue($postImage->is($postImagesQueried->sole()));

        $this->assertCount(1, $userImagesQueried);
        $this->assertTrue($userImage->is($userImagesQueried->sole()));
        $this->assertEquals(1, $userImagesQueried->sole()->users_count);
    }

    /** @test */
    public function test_power_join_has_with_morph_to_ignores_the_alias_of_another_query()
    {
        $post = factory(Post::class)->create();
        $image = factory(Image::class)->state('owner:post')->create(['imageable_id' => $post->id]);

        // reuses the model instance of an earlier query with an alias
        $image->newQuery()->from('images as old')->joinRelationship('translations')->toSql();

        $this->assertEquals([$image->id], $image->newQuery()->powerJoinHas('imageable', morphable: Post::class)->pluck('images.id')->all());
        $this->assertEquals([$image->id], Image::from('images as i')->select('i.*')->groupBy('i.id')->powerJoinHas('imageable', morphable: Post::class)->get()->modelKeys());
    }

    /** @test */
    public function test_power_join_has_morph_to_many()
    {
        [$postTag, $commentTag] = factory(Tag::class)->times(2)->create();
        [$taggedPost, $post] = factory(Post::class)->times(2)->create();
        [$comment, $taggedComment] = factory(Comment::class)->times(2)->create(['post_id' => $taggedPost->id]);

        $taggedPost->tags()->attach($postTag);
        $taggedComment->tags()->attach($commentTag);

        // the post and the tagged comment have the same id
        $this->assertSame($post->id, $taggedComment->id);

        $this->assertEquals([$taggedPost->id], Post::powerJoinHas('tags')->pluck('posts.id')->all());
        $this->assertEquals([$taggedComment->id], Comment::powerJoinHas('tags')->pluck('comments.id')->all());
        $this->assertEquals([$taggedPost->id], Post::powerJoinWhereHas('tags')->pluck('posts.id')->all());
        $this->assertEquals([$post->id], Post::powerJoinDoesntHave('tags')->pluck('posts.id')->all());
        $this->assertEquals([$postTag->id], Tag::powerJoinHas('posts')->pluck('tags.id')->all());
    }

    public function test_power_join_has_one_of_many()
    {
        $post = factory(Post::class)->create();
        factory(Comment::class)->state('approved')->create(['post_id' => $post->id, 'body' => 'best comment', 'votes' => 2]);

        $post2 = factory(Post::class)->create();
        factory(Comment::class)->state('approved')->create(['post_id' => $post2->id, 'body' => '2 best comment 2', 'votes' => 3]);
        $post3 = factory(Post::class)->create();

        $posts = Post::query()
            ->select('posts.*')
            ->powerJoinHas('bestComment')
            ->get();

        $postsLatest = Post::query()
            ->select('posts.*')
            ->powerJoinHas('lastComment')
            ->get();

        $this->assertCount(2, $posts);
        $this->assertCount(2, $postsLatest);
    }

    /** @test */
    public function test_power_join_has_uses_the_alias_of_the_main_table()
    {
        [$parent, $other] = factory(Category::class, 2)->create();
        $child = factory(Category::class)->create(['parent_id' => $parent->id]);
        $post = factory(Post::class)->create(['category_id' => $child->id]);
        factory(Comment::class)->create(['post_id' => $post->id]);
        $group = factory(Group::class)->create();
        $group->posts()->attach($post);
        factory(Group::class)->create();

        $this->assertEquals([$parent->id], Category::from('categories as c')->powerJoinHas('children', callback: fn ($join) => $join->as('children'))->get()->modelKeys());
        $this->assertEquals([$child->id], Category::from('categories as c')->powerJoinHas('posts.comments')->get()->modelKeys());
        $this->assertEquals([$group->id], Group::from('groups as g')->powerJoinHas('posts')->get()->modelKeys());
        $this->assertEquals([$parent->id, $other->id], Category::from('categories as c')->powerJoinDoesntHave('posts')->orderBy('c.id')->get()->modelKeys());
    }

    /** @test */
    public function test_the_alias_of_the_main_table_does_not_leak_to_other_queries_of_the_model()
    {
        $post = factory(Post::class)->create();
        $category = new Category();
        $category->newQuery()->from('categories as prior')->joinRelationship('posts')->toSql();

        $this->assertEquals([$post->category_id], $category->newQuery()->powerJoinHas('posts')->get()->modelKeys());
        $this->assertEquals([$post->category_id], $category->newQuery()->from('categories as c')->powerJoinHas('posts')->get()->modelKeys());
    }

    /** @test */
    public function test_nested_power_join_has_with_a_string()
    {
        $this->expectException(InvalidArgumentException::class);

        User::powerJoinHas('posts.comments', callback: 'p');
    }

    /** @test */
    public function test_nested_power_join_has_with_morph_to()
    {
        $post = factory(Post::class)->create();
        factory(Post::class)->create();
        $user = factory(User::class)->create();
        $userImage = factory(Image::class)->state('owner:user')->create(['imageable_id' => $post->user_id]);
        $postImage = factory(Image::class)->state('owner:post')->create(['imageable_id' => $post->id]);
        factory(Image::class)->state('owner:user')->create(['imageable_id' => $user->id]);
        $has = fn (string $model, string $relationship, string $morphable, $callback = null) => $model::powerJoinHas($relationship, callback: $callback, morphable: $morphable)->get()->modelKeys();

        $this->assertEquals([$userImage->id], $has(Image::class, 'imageable.posts', User::class));
        $this->assertEquals([$postImage->id], $has(Image::class, 'imageable.user', Post::class));
        $this->assertEquals([$post->id], $has(Post::class, 'images.imageable', Post::class, ['imageable' => 'p']));
        $this->assertEquals([$userImage->id], $has(Image::class, 'imageable.posts', User::class, ['imageable' => 'u']));

        // The nested join inside the callback has its own aliases.
        $callback = ['imageable' => fn ($join) => $join->as('p')->whereNotIn('p.id', Post::joinRelationship('user.groups')->select('posts.id'))];
        $this->assertEquals([$postImage->id], $has(Image::class, 'imageable.user', Post::class, $callback));
        $this->assertEquals([$postImage->id], Image::joinRelationship('imageable.user', $callback, morphable: Post::class)->get()->modelKeys());

        // Also when it fails.
        $callback = ['imageable' => function ($join) {
            $join->as('p');

            try {
                User::joinRelationship('posts.comments', ['comments' => fn ($join) => $join->missingScope()]);
                $this->fail('The scope should not exist.');
            } catch (InvalidArgumentException) {
            }
        }];
        $this->assertEquals([$postImage->id], $has(Image::class, 'imageable.user', Post::class, $callback));
        $this->assertEquals([$postImage->id], Image::joinRelationship('imageable.user', $callback, morphable: Post::class)->get()->modelKeys());
    }

    /** @test */
    public function test_the_callback_of_a_many_to_many_relationship_runs_once_with_the_related_model()
    {
        $group = factory(Group::class)->create();
        $group->posts()->attach($post = factory(Post::class)->create());
        $ids = [$post->id, 0];

        $query = Group::powerJoinWhereHas('posts', function ($join) use (&$ids) {
            $join->where($join->getModel()->getQualifiedKeyName(), array_shift($ids));
        });

        $this->assertEquals([$group->id], $query->get()->modelKeys());
    }

    /** @test */
    public function test_power_join_has_with_or()
    {
        [$withPost, $withComment, $withNothing] = factory(User::class, 3)->create();
        $post = factory(Post::class)->create(['user_id' => $withPost->id]);
        factory(Comment::class)->create(['user_id' => $withComment->id, 'post_id' => $post->id]);
        $ids = fn ($query) => $query->whereKey([$withPost->id, $withComment->id, $withNothing->id])->orderBy('users.id')->get()->modelKeys();

        $this->assertEquals([$withPost->id, $withComment->id], $ids(User::powerJoinHas('posts')->powerJoinHas('comments', '>=', 1, 'or')));
        $this->assertEquals([$withPost->id, $withNothing->id], $ids(User::powerJoinHas('posts')->powerJoinDoesntHave('comments', 'or')));
        $this->assertEquals([$withPost->id, $withComment->id], $ids(User::powerJoinHas('comments')->powerJoinHas('posts.category', '>=', 1, 'or')));
        $this->assertEquals([$withPost->id, $withNothing->id], $ids(User::powerJoinHas('posts')->powerJoinHas('comments', '>=', 1, 'OR NOT')));
    }

    /** @test */
    public function test_power_join_has_accepts_the_operators_of_the_database()
    {
        if (User::query()->getConnection()->getDriverName() !== 'pgsql') {
            $this->markTestSkipped('Only PostgreSQL has this operator in Laravel.');
        }

        [$withPost, $withNothing] = factory(User::class, 2)->create();
        factory(Post::class)->create(['user_id' => $withPost->id]);

        $this->assertEquals([$withNothing->id], User::powerJoinHas('posts', 'IS DISTINCT FROM', 1)->pluck('users.id')->all());
    }

    /** @test */
    public function test_perform_having_counts_the_related_table()
    {
        [$user1, $user2] = factory(User::class, 2)->create();
        factory(Post::class)->create(['user_id' => $user1->id]);
        [, $post2] = factory(Post::class, 2)->create(['user_id' => $user2->id]);
        factory(Comment::class, 2)->create(['post_id' => $post2->id]);

        foreach ([DB::table('users'), User::query()] as $query) {
            $query->select('users.id')->join('posts', 'posts.user_id', '=', 'users.id')->groupBy('users.id');
            (new User())->posts()->performHavingForEloquentPowerJoins($query, '>=', 2);

            $this->assertEquals([$user2->id], $query->get()->pluck('id')->all());
        }

        // A plain join can repeat the related rows, and each one counts.
        $query = User::query()->select('users.id')->join('posts', 'posts.user_id', '=', 'users.id')->join('comments', 'comments.post_id', '=', 'posts.id')->groupBy('users.id');
        (new User())->posts()->performHavingForEloquentPowerJoins($query, '=', 2);
        $this->assertEquals([$user2->id], $query->get()->modelKeys());

        // Without a join, and with a relationship as the query.
        $query = Post::query()->select('posts.user_id')->groupBy('posts.user_id');
        (new User())->posts()->performHavingForEloquentPowerJoins($query, '>=', 2);
        $this->assertEquals([$user2->id], $query->pluck('user_id')->all());

        $query = $user2->posts()->select('posts.id')->joinRelationship('comments')->groupBy('posts.id');
        (new Post())->comments()->performHavingForEloquentPowerJoins($query, '>=', 2);
        $this->assertEquals([$post2->id], $query->get()->modelKeys());

        // Another join repeats the related rows, but each one counts once. powerJoin() doesn't need a model, and another model can have the same table.
        $repeated = fn () => User::query()->select('users.id')->join('posts as repeated', 'repeated.user_id', '=', 'users.id')->groupBy('users.id');
        foreach ([(new User())->posts(), (new User())->hasMany((new class extends Post {})::class, 'user_id')] as $relation) {
            foreach ([
                $repeated()->powerJoin('posts', fn ($join) => $join->as('p')->on('p.user_id', '=', 'users.id')),
                $repeated()->joinRelationship('posts', 'p'),
            ] as $query) {
                $relation->performHavingForEloquentPowerJoins($query, '=', 2);
                $this->assertEquals([$user2->id], $query->get()->modelKeys());
            }
        }

        // A callback can change the table of the model.
        $query = $repeated()->powerJoinHas('posts', '=', 2, callback: fn ($join) => $join->getModel()?->setTable('renamed'));
        $this->assertEquals([$user2->id], $query->get()->modelKeys());

        // The same model with another table is another table.
        $query = User::query()->select('users.id')->join('posts', 'posts.user_id', '=', 'users.id')->groupBy('users.id')
            ->leftPowerJoin('comments', fn ($join) => $join->on('comments.id', '=', 'users.id')->whereRaw('1 = 0'), (new Post())->setTable('comments'));
        (new User())->posts()->performHavingForEloquentPowerJoins($query, '=', 2);
        $this->assertEquals([$user2->id], $query->get()->modelKeys());

        // The last power join is another table than the counted one.
        $query = Post::query()->select('posts.id')->leftJoinRelationship('comments')->groupBy('posts.id');
        (new User())->posts()->performHavingForEloquentPowerJoins($query, '>=', 1);
        $this->assertEqualsCanonicalizing(Post::query()->pluck('id')->all(), $query->get()->modelKeys());
    }

    /** @test */
    #[DataProvider('rawSqlProvider')]
    public function test_power_join_has_rejects_raw_sql(Closure $callback, string $message)
    {
        $query = User::powerJoinHas('posts');
        $sql = $query->toSql();

        try {
            $callback($query);
            $this->fail('The raw SQL was accepted.');
        } catch (InvalidArgumentException $exception) {
            $this->assertStringContainsString($message, $exception->getMessage());
        }

        // The query can still be used.
        $this->assertSame($sql, $query->toSql());
    }

    public static function rawSqlProvider(): array
    {
        return [
            'operator' => [fn ($query) => $query->powerJoinHas('comments', '>= 0 or 1 =', 1), 'The operator [>= 0 or 1 =] is not supported.'],
            'operator, nested' => [fn ($query) => $query->powerJoinHas('comments.post', '>= 0 or 1 =', 1), 'The operator [>= 0 or 1 =] is not supported.'],
            'operator, powerJoinWhereHas' => [fn ($query) => $query->powerJoinWhereHas('comments', null, '>= 0 or 1 =', 1), 'The operator [>= 0 or 1 =] is not supported.'],
            'boolean' => [fn ($query) => $query->powerJoinHas('comments', '>=', 1, 'or 1 = 1 or'), 'The boolean [or 1 = 1 or] is not supported.'],
            'boolean, powerJoinDoesntHave' => [fn ($query) => $query->powerJoinDoesntHave('comments', 'or 1 = 1 or'), 'The boolean [or 1 = 1 or] is not supported.'],
        ];
    }

    /** @test */
    public function test_other_joins_do_not_change_the_count()
    {
        [$onePost, $twoPosts, $noPosts] = factory(User::class, 3)->create();
        $post = factory(Post::class)->create(['user_id' => $onePost->id]);
        factory(Post::class, 2)->create(['user_id' => $twoPosts->id]);
        foreach ([$onePost, $twoPosts, $noPosts] as $user) {
            factory(Comment::class, 3)->create(['user_id' => $user->id, 'post_id' => $post->id]);
        }
        $ids = fn ($query) => $query->orderBy('users.id')->pluck('users.id')->all();

        foreach ([['>=', 2], ['=', 1], ['<', 2], ['>', 1], ['>=', 1], ['<', 1]] as [$operator, $count]) {
            $expected = $ids(User::has('posts', $operator, $count)->has('comments'));

            $this->assertEquals($expected, $ids(User::powerJoinHas('posts', $operator, $count)->powerJoinHas('comments')), "{$operator} {$count}");
            $this->assertEquals($expected, $ids(User::joinRelationship('comments')->powerJoinHas('posts', $operator, $count)), "{$operator} {$count}, after a join");
        }

        $this->assertEquals(2, User::powerJoinHas('posts', '>=', 2)->powerJoinHas('comments')->sole()->posts_count);
    }

    /** @test */
    public function test_rows_repeated_by_the_relationship_itself_are_counted()
    {
        User::resolveRelationUsing('commentedPosts', fn (User $user) => $user->hasManyThrough(Post::class, Comment::class, 'user_id', 'id', 'id', 'post_id'));

        [$user, $otherUser] = factory(User::class, 2)->create();
        $post = factory(Post::class)->create(['user_id' => $user->id]);
        $otherPost = factory(Post::class)->create(['user_id' => $otherUser->id]);
        factory(Comment::class, 2)->create(['user_id' => $user->id, 'post_id' => $post->id]);
        factory(Comment::class)->create(['user_id' => $user->id, 'post_id' => $otherPost->id]);
        $group = factory(Group::class)->create();
        $user->groups()->attach($group);
        $user->groups()->attach($group);
        $joinComments = fn ($query) => $query->join('comments', 'comments.post_id', '=', 'posts.id');

        $this->assertCount(1, User::has('groups', '=', 2)->get());
        $this->assertCount(1, User::powerJoinHas('groups', '=', 2)->get());

        $this->assertCount(1, User::has('commentedPosts', '=', 3)->get());
        $this->assertCount(1, User::powerJoinHas('commentedPosts', '=', 3)->get());

        $this->assertCount(1, User::whereHas('posts', $joinComments, '=', 2)->get());
        $this->assertCount(1, User::powerJoinWhereHas('posts', $joinComments, '=', 2)->get());

        // The three comments are on two posts. powerJoinHas() counts the three rows, and has() checks each comment on its own.
        $this->assertCount(0, User::has('comments.post', '=', 2)->get());
        $this->assertCount(0, User::powerJoinHas('comments.post', '=', 2)->get());
        $this->assertCount(1, User::powerJoinHas('comments.post', '=', 3)->get());
    }
}
