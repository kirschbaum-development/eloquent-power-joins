![Eloquent Power Joins](screenshots/eloquent-power-joins.jpg "Eloquent Power Joins")

# The Laravel magic you know, now applied to joins

![Laravel Supported Versions](https://img.shields.io/badge/laravel-11.x/12.x/13.x-green.svg)
[![run-tests](https://github.com/kirschbaum-development/eloquent-power-joins/actions/workflows/ci.yaml/badge.svg)](https://github.com/kirschbaum-development/eloquent-power-joins/actions/workflows/ci.yaml)
[![MIT Licensed](https://img.shields.io/badge/license-MIT-brightgreen.svg?style=flat-square)](LICENSE.md)
[![Latest Version on Packagist](https://img.shields.io/packagist/v/kirschbaum-development/eloquent-power-joins.svg?style=flat-square)](https://packagist.org/packages/kirschbaum-development/eloquent-power-joins)
[![Total Downloads](https://img.shields.io/packagist/dt/kirschbaum-development/eloquent-power-joins.svg?style=flat-square)](https://packagist.org/packages/kirschbaum-development/eloquent-power-joins)

Eloquent is very powerful, but it lacks a bit of the "Laravel way" when using joins. This package lets you write joins the Laravel way: more readable, with less code, and without leaking implementation details where they don't belong.

Instead of writing joins by hand:

```php
User::select('users.*')
    ->join('posts', 'posts.user_id', '=', 'users.id')
    ->join('comments', 'comments.post_id', '=', 'posts.id');
```

You can use the relationships you've already defined:

```php
User::joinRelationship('posts.comments');
```

For `latestOfMany()`, `oldestOfMany()` and `ofMany()`, the join selects the same row as Eloquent, including how it breaks ties. A left join keeps parents without a match. To include soft-deleted rows when choosing the latest post, define the relationship with `withTrashed()->latestOfMany()`.

Polymorphic relationships, soft deletes, model scopes, aliases and extra relationship conditions are all handled for you. You can also query relationship existence using joins and sort results by columns or aggregations from related tables:

```php
// Query relationship existence using joins instead of where exists
User::powerJoinHas('posts');

// Order by a related column
User::orderByPowerJoins('profile.city');

// Order by an aggregation on a related table
Post::orderByPowerJoinsCount('comments.id', 'desc');
```

For another aggregation, give `orderByPowerJoins()` the name of the function: `Post::orderByPowerJoins('comments.votes', 'desc', 'STDDEV')`. It can include a schema (`my_schema.my_function`). A name starts with a letter or underscore and has only letters, digits and underscores. An empty value means no aggregation. Anything else, such as an SQL expression, throws an `InvalidArgumentException`. Sorting by an aggregation needs the name of a column, so a JSON path such as `comments.meta->votes` throws one too.

`joinRelationship()` keeps filters defined on the relationship, including `whereIn()`, grouped conditions and `whereHas()`. For joins through another table, qualify intermediate columns (for example, `posts.published`) to put intermediate-only filters on the first join. Leave raw SQL out of aliased multi-table filters: Power Joins does not rewrite table names inside SQL strings.

Conditions for a single relationship can be a closure. On many-to-many relationships it applies to the related table; use an array with the table names as keys to filter the pivot table. In a nested `joinRelationship()`, conditions need an array with the relationship names as keys, and a closure or alias throws an `InvalidArgumentException`:

```php
Group::joinRelationship('posts', fn ($join) => $join->where('posts.published', true));

User::joinRelationship('posts.comments', [
    'comments' => fn ($join) => $join->where('comments.approved', true),
]);
```

The array can also have aliases, such as `['comments' => 'c']`. Keys that don't match are ignored, so you can use one array in many joins.

An `orWhere()` after the first condition of a callback stays inside parentheses, so it never bypasses the relationship or the scopes of `withGlobalScopes()`. If the callback starts with `orWhere()` or `orOn()`, its conditions are an alternative to the relationship, as in `whereHas()`.

A local scope that you call on the join applies to all the conditions of the callback before it, as on the model: `->where(...)->orWhere(...)->published()` only joins published posts. An `orWhere()` after the first condition of a local scope stays inside the scope. The same is true for scopes that you call in the methods of a custom Eloquent builder.

`withTrashed()` and `onlyTrashed()` change the soft delete condition of the relationship. A `whereNull('deleted_at')` in the callback or in a local scope stays. If the relationship has no such condition, for example after `withTrashed()`, `onlyTrashed()` adds one to the callback.

Changing the condition of the relationship doesn't count as a condition of the callback. In `->withTrashed()->orWhere(...)`, the `orWhere()` is still the first one, so it is an alternative to the relationship and can join rows of other parents. Use `where()` there.

When the join has an alias, you can keep using the table name in the callback, except in raw SQL and inside the subquery of a `whereIn()`. If the query or the callback uses the table another time, such as when it is joined to itself, the table name in a column comparison or a subquery can mean that other table, so use the alias for the joined table. Do the same when a raw table without `as` has the table name in its SQL, or when the model's table has a schema (`blog.posts`) and the query has a table or alias with the name alone (`posts`). Also use another alias for the join when a subquery already has a table with that alias.

In the scopes of `withGlobalScopes()`, the table name means the joined table, even when the query uses that table another time. Write it in the same case as in the model. A scope can still join another table with that name, and a subquery keeps the names of its own tables. Raw SQL and the queries given to `whereIn()`, `fromSub()`, `joinSub()` and `joinLateral()` are not changed.

If the query uses the table another time, and a subquery of a scope has a column with the table name (such as `posts.id`) in one of those parts, the whole subquery keeps the table name and can filter the other table. The package can't tell which table that column belongs to. In such a scope, use `$query->qualifyColumn('id')` for the columns of the model.

Joins use the alias of the main table, also when it comes from `fromSub()` or from a raw table or subquery with `as`:

```php
Comment::fromSub(Comment::where('approved', true), 'c')->joinRelationship('post');
```

Joining the same relationship again doesn't add another join. If the second call has a callback, its conditions are added to the existing join. Use an alias to join the relationship twice. If a callback throws, the query keeps the joins it had before the call.

When you only need the pivot table of a many-to-many relationship, `onlyPivot()` leaves the related table out. The callback is then for the pivot table. Soft deleted related rows are included, because that condition needs the related table. In a nested path, only the last relationship can use it:

```php
Group::joinRelationship('posts', fn ($join) => $join->onlyPivot()->where('post_groups.assigned_at', '>', now()->subWeek()));
```

You can also keep joining after a `morphTo` relationship, using the `morphable` model:

```php
Image::joinRelationship('imageable.user', morphable: Post::class);
Image::powerJoinHas('imageable.user', morphable: Post::class);
```

As in `has()`, the fourth argument of `powerJoinHas()` can be `'or'`, to match any of the conditions:

```php
User::powerJoinHas('posts')->powerJoinHas('comments', '>=', 1, 'or');
```

`powerJoinHas()` and `powerJoinWhereHas()` accept the operators of Laravel's query builder, and the boolean of `powerJoinHas()` and `powerJoinDoesntHave()` can be `'and'`, `'or'`, `'and not'` or `'or not'`. Other values throw an `InvalidArgumentException`.

Other joins can repeat the related rows. For direct relationships, such as `hasMany`, `powerJoinHas()` still counts each related row once:

```php
// Users with at least two posts and a comment. More comments don't increase the number of posts.
User::powerJoinHas('posts', '>=', 2)->powerJoinHas('comments');
```

Many-to-many, through and nested relationships, and callbacks that add a join, count every joined row. Other joins can make these counts too high, so use `has()` for the other relationship, as in `User::powerJoinHas('groups', '>=', 2)->has('comments')`. With `>= 1` and `< 1` the rows are right for every relationship, but the selected count column (`posts_count`) can be too high, also for direct relationships.

In a nested relationship, `powerJoinHas()` adds up the rows of all the parents. `User::powerJoinHas('posts.comments', '>=', 2)` returns users whose posts have two comments together, while `has()` needs one post with two comments.

## Documentation

You'll find the full documentation on [our documentation site](https://docs.kirschbaumdevelopment.com/projects/eloquent-power-joins/).

You can also read a more detailed explanation of the problems this package solves in [this blog post](https://kirschbaumdevelopment.com/insights/power-joins).

## Installation

You can install the package via composer:

```bash
composer require kirschbaum-development/eloquent-power-joins
```

## Testing

```bash
composer test
```

## Changelog

Please see [CHANGELOG](CHANGELOG.md) for more information on what has changed recently.

## Contributing

Please see [CONTRIBUTING](CONTRIBUTING.md) for details. If you're using AI tools, please also read our [AI policy](AI_POLICY.md).

## Security

If you discover any security related issues, please email security@kirschbaumdevelopment.com instead of using the issue tracker.

## Credits

- [Luis Dalmolin](https://github.com/luisdalmolin)
- [All Contributors](../../contributors)

## Sponsorship

Development of this package is sponsored by Kirschbaum Development Group, a developer driven company focused on problem solving, team building, and community. Learn more [about us](https://kirschbaumdevelopment.com) or [join us](https://careers.kirschbaumdevelopment.com)!

## License

The MIT License (MIT). Please see [License File](LICENSE.md) for more information.
