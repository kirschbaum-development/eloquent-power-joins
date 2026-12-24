<?php

namespace Kirschbaum\PowerJoins\Tests;

use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use InvalidArgumentException;
use Kirschbaum\PowerJoins\Tests\Models\Address;
use Kirschbaum\PowerJoins\Tests\Models\Category;
use Kirschbaum\PowerJoins\Tests\Models\Comment;
use Kirschbaum\PowerJoins\Tests\Models\Post;
use Kirschbaum\PowerJoins\Tests\Models\RequestedAddress;
use Kirschbaum\PowerJoins\Tests\Models\User;
use Kirschbaum\PowerJoins\Tests\Models\UserProfile;

class OrderByTest extends TestCase
{
    /** @test */
    public function test_order_by_relationship()
    {
        $cities = ['Veneza', 'New York', 'Manchester', 'Los Angeles', 'Atlanta'];

        $users = factory(User::class)->times(5)->create()->each(function (User $user, $index) use ($cities) {
            factory(UserProfile::class)->create([
                'user_id' => $user->id,
                'city' => $cities[$index],
            ]);
        });

        $users = User::with('profile')->orderByPowerJoins('profile.city')->get();

        // making sure left join do not throw exceptions
        User::with('profile')->orderByLeftPowerJoins('profile.city')->get();

        $this->assertEquals('Atlanta', $users->get(0)->profile->city);
        $this->assertEquals('Los Angeles', $users->get(1)->profile->city);
        $this->assertEquals('Manchester', $users->get(2)->profile->city);
        $this->assertEquals('New York', $users->get(3)->profile->city);
        $this->assertEquals('Veneza', $users->get(4)->profile->city);
    }

    /** @test */
    public function test_order_by_relationship_with_concat()
    {
        if (DB::connection() instanceof PostgresConnection) {
            User::with('profile')
                ->select('user_profiles.*', DB::raw('CONCAT(user_profiles.city, \', \', user_profiles.state) as locale'))
                ->orderByPowerJoins(['profile', DB::raw('locale')])
                ->get();

            User::with('profile')
                ->orderByPowerJoins(['profile', DB::raw('CONCAT(user_profiles.city, \', \', user_profiles.state)')])
                ->get();

            $this->expectNotToPerformAssertions();

            return;
        }

        User::with('profile')
            ->select('user_profiles.*', DB::raw('CONCAT("%s, %s", user_profiles.city, user_profiles.state) as locale'))
            ->orderByPowerJoins(['profile', DB::raw('locale')])
            ->get();

        User::with('profile')
            ->orderByPowerJoins(['profile', DB::raw('CONCAT("%s, %s", user_profiles.city, user_profiles.state)')])
            ->get();

        $this->expectNotToPerformAssertions();
    }

    /** @test */
    public function test_can_call_twice_in_a_row()
    {
        $user = new User();

        $user->posts()->orderByPowerJoins('comments.created_at', 'desc')->get();
        $user->posts()->orderByPowerJoins('comments.created_at', 'desc')->get();

        $this->assertTrue(true, 'No exceptions, we are good :)');
    }

    /** @test */
    public function test_order_by_nested_relationship()
    {
        // just making sure the query doesn't throw any exceptions
        User::orderByPowerJoins('posts.category.title', 'desc')->get();

        $query = User::orderByPowerJoins('posts.category.title', 'desc')->toSql();

        // making sure left join do not throw exceptions
        User::orderByLeftPowerJoins('posts.category.title', 'desc')->toSql();

        $this->assertQueryContains(
            'select "users".* from "users"',
            $query
        );

        $this->assertQueryContains(
            'order by "categories"."title" desc',
            $query
        );
    }

    /**
     * @test
     *
     * @covers \Kirschbaum\PowerJoins\PowerJoins::scopeOrderByPowerJoinsCount
     */
    public function test_order_by_relationship_count()
    {
        [$user1, $user2, $user3] = factory(User::class, 3)->create();
        factory(Post::class)->times(2)->create(['user_id' => $user1->id]);
        factory(Post::class)->times(4)->create(['user_id' => $user2->id]);
        factory(Post::class)->times(6)->create(['user_id' => $user3->id]);

        $users = User::orderByPowerJoinsCount('posts.id', 'desc')->get();

        // making sure left join do not throw exceptions
        User::orderByLeftPowerJoinsCount('posts.id', 'desc')->get();

        $this->assertEquals($user3->id, $users->get(0)->id);
        $this->assertEquals($user2->id, $users->get(1)->id);
        $this->assertEquals($user1->id, $users->get(2)->id);
    }

    /**
     * @test
     *
     * @covers \Kirschbaum\PowerJoins\PowerJoins::scopeOrderByPowerJoinsSum
     */
    public function test_order_by_relationship_sum()
    {
        [$post1, $post2, $post3] = factory(Post::class, 3)->create();
        factory(Comment::class)->times(6)->create(['post_id' => $post1->id, 'votes' => 1]);  // 6 SUM
        factory(Comment::class)->times(2)->create(['post_id' => $post2->id, 'votes' => 10]); // 20 SUM
        factory(Comment::class)->times(4)->create(['post_id' => $post3->id, 'votes' => 3]);  // 12 SUM

        $posts = Post::orderByPowerJoinsSum('comments.votes', 'desc')->get();

        // making sure left join do not throw exceptions
        User::orderByLeftPowerJoinsSum('posts.id', 'desc')->get();

        $this->assertCount(3, $posts);
        $this->assertEquals($post2->id, $posts->get(0)->id);
        $this->assertEquals($post3->id, $posts->get(1)->id);
        $this->assertEquals($post1->id, $posts->get(2)->id);
    }

    /**
     * @test
     *
     * @covers \Kirschbaum\PowerJoins\PowerJoins::scopeOrderByPowerJoinsAvg
     */
    public function test_order_by_relationship_avg()
    {
        [$post1, $post2, $post3] = factory(Post::class, 3)->create();
        factory(Comment::class)->times(6)->create(['post_id' => $post1->id, 'votes' => 1]);  // 6 SUM
        factory(Comment::class)->times(2)->create(['post_id' => $post2->id, 'votes' => 10]); // 20 SUM
        factory(Comment::class)->times(4)->create(['post_id' => $post3->id, 'votes' => 3]);  // 12 SUM

        $posts = Post::orderByPowerJoinsAvg('comments.votes', 'desc')->get();

        // making sure left join do not throw exceptions
        User::orderByLeftPowerJoinsAvg('posts.id', 'desc')->get();

        $this->assertCount(3, $posts);
        $this->assertEquals($post2->id, $posts->get(0)->id);
        $this->assertEquals($post3->id, $posts->get(1)->id);
        $this->assertEquals($post1->id, $posts->get(2)->id);
    }

    /**
     * @test
     *
     * @covers \Kirschbaum\PowerJoins\PowerJoins::scopeOrderByPowerJoinsMin
     * @covers \Kirschbaum\PowerJoins\PowerJoins::scopeOrderByPowerJoinsMax
     */
    public function test_order_by_relationship_min_and_max()
    {
        [$post1, $post2, $post3] = factory(Post::class, 3)->create();
        factory(Comment::class)->create(['post_id' => $post3->id, 'votes' => 5]);
        factory(Comment::class)->create(['post_id' => $post3->id, 'votes' => 3]);
        factory(Comment::class)->create(['post_id' => $post2->id, 'votes' => 1]);
        factory(Comment::class)->create(['post_id' => $post2->id, 'votes' => 2]);
        factory(Comment::class)->create(['post_id' => $post1->id, 'votes' => 10]);
        factory(Comment::class)->create(['post_id' => $post1->id, 'votes' => 0]);

        $posts = Post::orderByPowerJoinsMin('comments.votes')->get();
        $this->assertCount(3, $posts);

        $this->assertEquals($post1->id, $posts->get(0)->id);
        $this->assertEquals($post2->id, $posts->get(1)->id);
        $this->assertEquals($post3->id, $posts->get(2)->id);

        $posts = Post::orderByPowerJoinsMax('comments.votes')->get();
        $this->assertCount(3, $posts);
        $this->assertEquals($post2->id, $posts->get(0)->id);
        $this->assertEquals($post3->id, $posts->get(1)->id);
        $this->assertEquals($post1->id, $posts->get(2)->id);

        // making sure left join do not throw exceptions
        User::orderByLeftPowerJoinsMin('comments.votes')->get();
        User::orderByLeftPowerJoinsMax('comments.votes')->get();
    }

    /** @test */
    public function test_order_by_relationship_with_relationship_alias()
    {
        $query = User::orderByPowerJoins('posts.category.title', 'desc', aliases: [
            'posts' => fn ($join) => $join->as('posts_alias'),
            'category' => fn ($join) => $join->as('category_alias'),
        ]);

        $this->assertQueryContains(
            'select "users".* from "users" inner join "posts" as "posts_alias" on "posts_alias"."user_id" = "users"."id" and "posts_alias"."deleted_at" is null inner join "categories" as "category_alias" on "posts_alias"."category_id" = "category_alias"."id" where "users"."deleted_at" is null order by "category_alias"."title" desc',
            $query->toSql()
        );

        $query->get();

        $this->assertTrue(true, 'No exceptions, we are good :)');
    }

    /** @test */
    public function test_order_by_relationship_aggregation_with_relationship_alias()
    {
        $query = User::orderByPowerJoins('comments.votes', 'desc', 'sum', 'leftJoin', aliases: 'comments_alias');

        $this->assertQueryContains(
            'select "users".*, sum(comments_alias.votes) as comments_alias_votes_sum from "users" left join "comments" as "comments_alias" on "comments_alias"."user_id" = "users"."id" where "users"."deleted_at" is null group by "users"."id" order by comments_alias_votes_sum desc',
            $query->toSql()
        );

        $query->get();

        $this->assertTrue(true, 'No exceptions, we are good :)');
    }

    public function test_order_by_has_one_of_many_with_soft_delete()
    {
        $address1 = factory(Address::class)->create();
        $requestedAt = now();
        factory(RequestedAddress::class)->create(['kvh_code' => $address1->kvh_code, 'requested_at' => now()])->delete();
        factory(RequestedAddress::class)->create(['kvh_code' => $address1->kvh_code, 'requested_at' => now()->addSeconds()]);

        $address2 = factory(Address::class)->create();
        factory(RequestedAddress::class)->create(['kvh_code' => $address2->kvh_code, 'requested_at' => now()->addSeconds(2)]);
        factory(RequestedAddress::class)->create(['kvh_code' => $address2->kvh_code, 'requested_at' => now()->addSeconds(3)])->delete();

        $addressesOrderedByLatestRequested = Address::orderByPowerJoins('latest_requested_address.created_at', 'desc')->get();

        $this->assertCount(2, $addressesOrderedByLatestRequested);

        // making sure left join do not throw exceptions
        Address::orderByLeftPowerJoins('latest_requested_address.created_at', 'desc')->get();
    }

    /** @test */
    public function test_order_by_an_aggregation_uses_the_alias_of_the_main_table()
    {
        [$one, $two] = factory(Category::class, 2)->create();
        factory(Post::class)->create(['category_id' => $one->id]);
        factory(Post::class, 2)->create(['category_id' => $two->id]);

        $query = Category::from('categories as c')->orderByPowerJoinsCount('posts.id', 'desc');

        $this->assertEquals([$two->id, $one->id], $query->get()->modelKeys());
    }

    /** @test */
    public function test_order_by_an_aggregation_with_an_alias_that_needs_quotes()
    {
        [$one, $two] = factory(Category::class, 2)->create();
        factory(Post::class)->create(['category_id' => $one->id]);
        factory(Post::class, 2)->create(['category_id' => $two->id]);

        $query = Category::orderByPowerJoins('posts.id', 'desc', 'COUNT', aliases: '1-posts');

        $this->assertEquals([$two->id, $one->id], $query->get()->modelKeys());
    }

    /** @test */
    public function test_order_by_uses_the_requested_relationship_when_the_table_is_joined_twice()
    {
        [$first, $second] = factory(Post::class, 2)->create();
        factory(Comment::class)->create(['post_id' => $first->id, 'user_id' => $second->user_id, 'votes' => 1]);
        factory(Comment::class)->create(['post_id' => $second->id, 'user_id' => $first->user_id, 'votes' => 2]);

        $query = User::joinRelationship('comments')->orderByPowerJoins('posts.comments.votes', aliases: ['posts' => 'p']);
        $this->assertEquals([$first->user_id, $second->user_id], $query->get()->modelKeys());

        $query = User::joinRelationship('comments')->joinRelationship('posts.comments', ['comments' => 'c'])->orderByPowerJoins('comments.votes');
        $this->assertEquals([$second->user_id, $first->user_id], $query->clone()->get()->modelKeys());
    }

    /** @test */
    public function test_order_by_with_callbacks()
    {
        $second = factory(Comment::class)->create(['votes' => 2])->post;
        $first = factory(Comment::class)->create(['votes' => 1])->post;
        $post = fn (string $sort, $aliases) => Post::orderByPowerJoins($sort, aliases: $aliases)->get()->modelKeys();
        $user = fn (string $sort, $aliases) => User::orderByPowerJoins($sort, aliases: $aliases)->get()->modelKeys();

        $this->assertEquals([$first->id, $second->id], $post('comments.votes', fn ($join) => $join->as('c')));
        $this->assertEquals([$first->id, $second->id], $post('comments.votes', ['comments' => 'c']));
        $this->assertEquals([$first->id], $post('comments.votes', fn ($join) => $join->where('comments.votes', 1)));
        $this->assertEquals([$first->user_id], $user('posts.comments.votes', ['comments' => fn ($join) => $join->where('comments.votes', 1)]));
        $this->assertEquals([$first->user_id, $second->user_id], $user('posts.comments.votes', ['posts' => fn ($join) => $join->as('p')]));
        $this->assertEquals([$first->user_id, $second->user_id], $user('posts.comments.votes', ['posts.comments' => fn ($join) => $join->as('c')]));
    }

    /** @test */
    public function test_order_by_only_accepts_a_function_name_as_the_aggregation()
    {
        foreach (['COUNT(*), (select title from posts limit 1) as leaked, COUNT', 'COUNT(distinct', "SUM\n", '1'] as $aggregation) {
            $query = User::query();
            $sql = $query->toSql();

            try {
                $query->orderByPowerJoins('posts.id', 'asc', $aggregation);
                $this->fail("[{$aggregation}] was accepted.");
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString('is not supported', $exception->getMessage());
            }

            $this->assertSame($sql, $query->toSql());
        }

        $this->assertSame(User::orderByPowerJoins('posts.id')->toSql(), User::orderByPowerJoins('posts.id', 'asc', '')->toSql());
    }

    /** @test */
    public function test_order_by_aggregation_rejects_a_json_path()
    {
        foreach (["posts.id->x'), (select 1", 'posts.title->rank.value', ['posts', "id->x'), (select 1"]] as $sort) {
            $query = User::query();
            $sql = $query->toSql();

            try {
                $query->orderByPowerJoinsCount($sort);
                $this->fail('The JSON path was accepted.');
            } catch (InvalidArgumentException $exception) {
                $this->assertStringContainsString("An aggregation can't sort by a JSON path.", $exception->getMessage());
            }

            $this->assertSame($sql, $query->toSql());
        }
    }

    /** @test */
    public function test_order_by_with_a_function_of_a_schema()
    {
        $query = User::query()->orderByPowerJoins('posts.id', 'desc', 'pg_catalog.sum');

        $this->assertQueryContains('pg_catalog.sum(posts.id) as posts_id_pg_catalog_sum', $query->toSql());

        if (DB::connection() instanceof PostgresConnection) {
            [$first, $second] = factory(Post::class, 2)->create();

            $this->assertEquals([$second->user_id, $first->user_id], $query->get()->modelKeys());
        }
    }
}
