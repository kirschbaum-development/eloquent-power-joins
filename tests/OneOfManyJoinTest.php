<?php

namespace Kirschbaum\PowerJoins\Tests;

use Kirschbaum\PowerJoins\PowerJoinClause;
use Kirschbaum\PowerJoins\Tests\Models\Comment;
use Kirschbaum\PowerJoins\Tests\Models\Image;
use Kirschbaum\PowerJoins\Tests\Models\Post;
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
            'ofMany with conditions' => [fn (Post $post) => $post->hasOne(Comment::class)->ofMany(['votes' => 'max'], function ($query) {
                $query->whereIn('votes', [0, 1])->where('approved', true);
            })],
        ];
    }

    /** @test */
    #[DataProvider('relationships')]
    public function test_join_uses_the_same_row_as_the_relationship(callable $relationship)
    {
        Post::resolveRelationUsing('oneComment', $relationship);

        [$post1, $post2, $post3] = factory(Post::class, 3)->create();

        foreach ([[$post1, 1, false], [$post1, 2, true], [$post1, 0, true], [$post1, 2, true], [$post1, 1, true], [$post2, 5, true]] as [$post, $votes, $approved]) {
            factory(Comment::class)->create(['post_id' => $post->id, 'user_id' => $post->user_id, 'votes' => $votes, 'approved' => $approved]);
        }

        $expected = Post::with('oneComment')->get()->mapWithKeys(fn (Post $post) => [$post->id => $post->oneComment?->id]);
        $existing = $expected->filter();

        $this->assertNotNull($expected[$post1->id]);
        $this->assertNull($expected[$post3->id]);

        $alias = fn (PowerJoinClause $join) => $join->as('c');

        $this->assertEquals($existing->all(), $this->commentIds(Post::joinRelationship('oneComment'), 'comments'));
        $this->assertEquals($existing->all(), $this->commentIds(Post::joinRelationship('oneComment', $alias), 'c'));
        $this->assertEquals($existing->all(), $this->commentIds($post1->newQuery()->joinRelationship('oneComment'), 'comments'));
        $this->assertEquals($expected->all(), $this->commentIds(Post::leftJoinRelationship('oneComment'), 'comments'));
        $this->assertEquals($expected->all(), $this->commentIds(Post::leftJoinRelationship('oneComment', $alias), 'c'));
        $this->assertEqualsCanonicalizing($existing->keys()->all(), Post::powerJoinHas('oneComment')->pluck('posts.id')->all());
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

    protected function commentIds($query, string $table): array
    {
        $rows = $query->orderBy('posts.id')->get(['posts.id', "{$table}.id as comment_id"]);

        $this->assertCount($rows->unique('id')->count(), $rows);

        return $rows->pluck('comment_id', 'id')->all();
    }
}
