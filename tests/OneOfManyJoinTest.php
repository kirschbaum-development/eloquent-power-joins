<?php

namespace Kirschbaum\PowerJoins\Tests;

use Kirschbaum\PowerJoins\PowerJoinClause;
use Kirschbaum\PowerJoins\Tests\Models\Comment;
use Kirschbaum\PowerJoins\Tests\Models\Image;
use Kirschbaum\PowerJoins\Tests\Models\Post;
use Kirschbaum\PowerJoins\Tests\Models\User;
use PHPUnit\Framework\Attributes\DataProvider;

class OneOfManyJoinTest extends TestCase
{
    public static function relationships(): array
    {
        return [
            'latestOfMany' => [fn (Post $post) => $post->hasOne(Comment::class)->latestOfMany()],
            'oldestOfMany' => [fn (Post $post) => $post->hasOne(Comment::class)->oldestOfMany()],
            'ofMany max' => [fn (Post $post) => $post->hasOne(Comment::class)->ofMany('votes', 'max')],
            'ofMany min' => [fn (Post $post) => $post->hasOne(Comment::class)->ofMany('votes', 'min')],
            'latestOfMany with the same values' => [fn (Post $post) => $post->hasOne(Comment::class)->latestOfMany('votes')],
            'oldestOfMany with the same values' => [fn (Post $post) => $post->hasOne(Comment::class)->oldestOfMany('votes')],
            'latestOfMany with null values' => [fn (Post $post) => $post->hasOne(Comment::class)->latestOfMany('created_at')],
            'oldestOfMany with null values' => [fn (Post $post) => $post->hasOne(Comment::class)->oldestOfMany('created_at')],
            'ofMany with many columns' => [fn (Post $post) => $post->hasOne(Comment::class)->ofMany(['votes' => 'max', 'created_at' => 'min'])],
            'ofMany with conditions' => [fn (Post $post) => $post->hasOne(Comment::class)->ofMany(['votes' => 'max'], function ($query) {
                $query->whereIn('votes', [0, 1])->where('approved', true);
            })],
            'ofMany with orWhere' => [fn (Post $post) => $post->hasOne(Comment::class)->ofMany(['id' => 'max'], function ($query) {
                $query->where('approved', true)->orWhere('votes', '>', 1);
            })],
        ];
    }

    /** @test */
    #[DataProvider('relationships')]
    public function test_join_uses_the_same_row_as_the_relationship(callable $relationship)
    {
        Post::resolveRelationUsing('oneComment', $relationship);

        [$post1, $post2, $post3] = $this->createComments();

        $this->assertJoinsUseTheSameRows($post1, $post3);
    }

    /** @test */
    public function test_join_with_conditions_on_the_foreign_key()
    {
        [$post1, $post2, $post3] = $this->createComments();

        Post::resolveRelationUsing('oneComment', fn (Post $post) => $post->hasOne(Comment::class)->ofMany(['id' => 'max'], function ($query) use ($post1, $post2) {
            $query->whereIn('comments.post_id', [$post1->id, $post2->id]);
        }));

        $this->assertJoinsUseTheSameRows($post1, $post3);

        Post::resolveRelationUsing('oneComment', fn (Post $post) => $post->hasOne(Comment::class)->ofMany(['id' => 'max'], function ($query) use ($post1) {
            $query->where('comments.post_id', $post1->id);
        }));

        $this->assertJoinsUseTheSameRows($post1, $post2);
    }

    /** @test */
    public function test_join_with_morph_one_of_many()
    {
        Post::resolveRelationUsing('lastImage', fn (Post $post) => $post->morphOne(Image::class, 'imageable')->latestOfMany());

        $post = factory(Post::class)->create();
        $images = factory(Image::class, 2)->state('owner:post')->create(['imageable_id' => $post->id]);
        factory(Image::class)->state('owner:user')->create(['imageable_id' => $post->id]);

        $this->assertEquals([$images[1]->id], Post::joinRelationship('lastImage')->pluck('images.id')->all());
        $this->assertEquals([$images[1]->id], Post::leftJoinRelationship('lastImage')->pluck('images.id')->all());
        $this->assertCount(1, Post::powerJoinHas('lastImage')->get());
    }

    /** @test */
    public function test_join_with_soft_deleted_rows()
    {
        [$user1, $user2, $user3, $user4] = factory(User::class, 4)->create();

        foreach ([[$user1, true], [$user2, false], [$user3, true], [$user3, false], [$user4, false], [$user4, true]] as [$user, $trashed]) {
            $post = factory(Post::class)->create(['user_id' => $user->id]);

            if ($trashed) {
                $post->delete();
            }
        }

        foreach ([fn (User $user) => $user->hasOne(Post::class)->latestOfMany(), fn (User $user) => $user->hasOne(Post::class)->withTrashed()->latestOfMany()] as $relationship) {
            User::resolveRelationUsing('latestPost', $relationship);

            $expected = User::with('latestPost')->get()->mapWithKeys(fn (User $user) => [$user->id => $user->latestPost?->id]);

            $this->assertEquals($expected->filter()->all(), User::joinRelationship('latestPost')->get(['users.id', 'posts.id as post_id'])->pluck('post_id', 'id')->all());
            $this->assertEqualsCanonicalizing(
                User::whereHas('latestPost', fn ($query) => $query->onlyTrashed())->pluck('id')->all(),
                User::powerJoinWhereHas('latestPost', fn ($join) => $join->onlyTrashed())->pluck('users.id')->all()
            );
        }
    }

    protected function createComments(): array
    {
        [$post1, $post2, $post3] = factory(Post::class, 3)->create();

        foreach ([
            [$post1, 1, false, '2026-01-03'],
            [$post1, 2, true, '2026-01-01'],
            [$post1, 0, true, null],
            [$post1, 2, true, '2026-01-02'],
            [$post1, 1, true, '2026-01-01'],
            [$post1, 0, true, '2026-01-05'],
            [$post2, 5, true, null],
            [$post2, 1, false, '2026-01-04'],
        ] as [$post, $votes, $approved, $createdAt]) {
            factory(Comment::class)->create([
                'post_id' => $post->id,
                'user_id' => $post->user_id,
                'votes' => $votes,
                'approved' => $approved,
                'created_at' => $createdAt,
            ]);
        }

        return [$post1, $post2, $post3];
    }

    protected function assertJoinsUseTheSameRows(Post $existing, Post $missing): void
    {
        $expected = Post::with('oneComment')->get()->mapWithKeys(fn (Post $post) => [$post->id => $post->oneComment?->id]);
        $joined = $expected->filter();

        $this->assertNotNull($expected[$existing->id]);
        $this->assertNull($expected[$missing->id]);

        $alias = fn (PowerJoinClause $join) => $join->as('c');

        $this->assertEquals($joined->all(), $this->commentIds(Post::joinRelationship('oneComment'), 'comments'));
        $this->assertEquals($joined->all(), $this->commentIds(Post::joinRelationship('oneComment', $alias), 'c'));
        $this->assertEquals($joined->all(), $this->commentIds($existing->newQuery()->joinRelationship('oneComment'), 'comments'));
        $this->assertEquals($expected->all(), $this->commentIds(Post::leftJoinRelationship('oneComment'), 'comments'));
        $this->assertEquals($expected->all(), $this->commentIds(Post::leftJoinRelationship('oneComment', $alias), 'c'));
        $this->assertEqualsCanonicalizing($joined->keys()->all(), Post::powerJoinHas('oneComment')->pluck('posts.id')->all());
    }

    protected function commentIds($query, string $table): array
    {
        $rows = $query->orderBy('posts.id')->get(['posts.id', "{$table}.id as comment_id"]);

        $this->assertCount($rows->unique('id')->count(), $rows);

        return $rows->pluck('comment_id', 'id')->all();
    }
}
