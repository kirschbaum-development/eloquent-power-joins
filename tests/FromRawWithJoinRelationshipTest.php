<?php

namespace Kirschbaum\PowerJoins\Tests;

use Closure;
use Illuminate\Support\Facades\DB;
use Kirschbaum\PowerJoins\Tests\Models\Comment;
use Kirschbaum\PowerJoins\Tests\Models\Post;
use Kirschbaum\PowerJoins\Tests\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;

class FromRawWithJoinRelationshipTest extends TestCase
{
    /**
     * Get the boolean true value for the current database driver.
     */
    protected function getBooleanTrueValue(): string
    {
        $driver = DB::getDriverName();

        return match ($driver) {
            'pgsql' => 'true',
            'sqlite' => '1',
            default => '1', // MySQL and others use 1
        };
    }

    /** @test */
    public function test_left_join_relationship_with_from_raw_cte()
    {
        // Skip CTE test for SQLite as it has limited CTE support in subqueries
        if (DB::getDriverName() === 'sqlite') {
            $this->markTestSkipped('SQLite has limited CTE support in subqueries');
        }

        $user = factory(User::class)->create(['name' => 'John Doe']);
        factory(Post::class)->create([
            'user_id' => $user->id,
            'title' => 'Test Post',
            'published' => true,
        ]);

        $boolTrue = $this->getBooleanTrueValue();

        // Using fromRaw with a CTE (Common Table Expression)
        $query = Post::fromRaw("(
            WITH active_posts AS (
                SELECT * FROM posts WHERE published = {$boolTrue}
            )
            SELECT * FROM active_posts
        ) as posts")
            ->leftJoinRelationship('user');

        // Should not throw TypeError
        $result = $query->get();

        $this->assertCount(1, $result);
        $this->assertEquals('Test Post', $result->first()->title);
    }

    /** @test */
    public function test_join_relationship_with_from_raw_subquery()
    {
        $user = factory(User::class)->create(['name' => 'Jane Doe']);
        factory(Post::class)->create([
            'user_id' => $user->id,
            'title' => 'Another Test',
            'published' => true,
        ]);

        $boolTrue = $this->getBooleanTrueValue();

        // Using fromRaw with a subquery
        $query = Post::fromRaw("(
            SELECT * FROM posts WHERE published = {$boolTrue}
        ) as posts")
            ->joinRelationship('user');

        // Should not throw TypeError
        $result = $query->get();

        $this->assertCount(1, $result);
        $this->assertEquals('Another Test', $result->first()->title);
    }

    /** @test */
    public function test_order_by_left_power_joins_with_from_raw()
    {
        $user = factory(User::class)->create(['name' => 'Alice']);
        factory(Post::class)->create([
            'user_id' => $user->id,
            'title' => 'First Post',
            'published' => true,
        ]);

        $boolTrue = $this->getBooleanTrueValue();

        // Using fromRaw with orderByLeftPowerJoins
        $query = Post::fromRaw("(
            SELECT * FROM posts WHERE published = {$boolTrue}
        ) as posts")
            ->orderByLeftPowerJoins('user.name', 'asc');

        // Should not throw TypeError
        $result = $query->get();

        $this->assertCount(1, $result);
        $this->assertEquals('First Post', $result->first()->title);
    }

    /** @test */
    public function test_right_join_relationship_with_from_raw()
    {
        $user = factory(User::class)->create(['name' => 'Bob']);
        factory(Post::class)->create([
            'user_id' => $user->id,
            'title' => 'Right Join Test',
            'published' => true,
        ]);

        $boolTrue = $this->getBooleanTrueValue();

        // Using fromRaw with rightJoinRelationship
        $query = Post::fromRaw("(
            SELECT * FROM posts WHERE published = {$boolTrue}
        ) as posts")
            ->rightJoinRelationship('user');

        // Should not throw TypeError
        $result = $query->get();

        $this->assertGreaterThanOrEqual(1, $result->count());
    }

    /** @test */
    public function test_nested_join_relationship_with_from_raw()
    {
        $user = factory(User::class)->create(['name' => 'Charlie']);
        $post = factory(Post::class)->create([
            'user_id' => $user->id,
            'title' => 'Nested Test',
            'published' => true,
        ]);
        factory(Comment::class)->create([
            'post_id' => $post->id,
            'user_id' => $user->id,
            'body' => 'Test comment',
        ]);

        $boolTrue = $this->getBooleanTrueValue();

        // Using fromRaw with nested relationship
        $query = Post::fromRaw("(
            SELECT * FROM posts WHERE published = {$boolTrue}
        ) as posts")
            ->leftJoinRelationship('comments.user');

        // Should not throw TypeError
        $result = $query->get();

        $this->assertCount(1, $result);
        $this->assertEquals('Nested Test', $result->first()->title);
    }

    public static function mainTablesWithAnAlias(): array
    {
        return [
            'fromSub' => [fn () => Comment::fromSub(Comment::where('body', 'not like', '%)%'), 'c')],
            'fromSub with a quoted parenthesis' => [fn () => Comment::fromSub(Comment::whereRaw("body <> 'it''s :)'"), 'c')],
            'raw table' => [fn () => Comment::fromRaw('comments as c')],
            'raw subquery' => [fn () => Comment::fromRaw("(\nselect * from comments where (votes = 0)\n) AS c")],
        ];
    }

    /** @test */
    #[DataProvider('mainTablesWithAnAlias')]
    public function test_joins_use_the_alias_of_a_raw_main_table(Closure $query)
    {
        $comment = factory(Comment::class)->create();

        $this->assertEquals([$comment->id], $query()->joinRelationship('post')->get()->modelKeys());
        $this->assertEquals([$comment->id], $query()->joinRelationship('post.category')->get()->modelKeys());
        $this->assertEquals([$comment->id], $query()->select('c.id')->powerJoinHas('post')->get()->modelKeys());
        $this->assertEquals([$comment->id], $query()->select('c.id')->orderByPowerJoinsCount('post.id')->get()->modelKeys());
    }

    /** @test */
    public function test_joins_keep_the_table_name_with_several_raw_main_tables()
    {
        foreach (['comments, users as u', '(select 1 as one) as o, (select 2 as two) as t'] as $from) {
            $this->assertQueryContains('on comments.post_id = posts.id', Comment::fromRaw($from)->joinRelationship('post')->toSql());
        }
    }

    /** @test */
    public function test_from_sub_with_a_table_prefix()
    {
        DB::connection()->setTablePrefix('app_');

        try {
            $sql = Comment::fromSub(Comment::query(), 'c')->joinRelationship('post')->toSql();
        } finally {
            DB::connection()->setTablePrefix('');
        }

        $this->assertQueryContains('as app_c inner join app_posts on app_c.post_id = app_posts.id', $sql);
    }
}
