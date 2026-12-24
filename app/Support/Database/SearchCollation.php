<?php

namespace App\Support\Database;

use App\Support\BodyFormat;
use App\Support\MarkSeparatorParser;
use Illuminate\Database\Connection;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * Every member-typed search and every name order goes through here, so the comparison is chosen
 * once per engine (docs/internals/text-comparison.md, "Search and name order").
 */
final class SearchCollation
{
    private const ESCAPE = '!';

    /** A bare placeholder is prepared as binary, which takes no COLLATE (error 1253), by MariaDB before 10.11.9, by 11.4 before 11.4.3 and by MySQL before 8.0.22. */
    private const BOUND = 'CONVERT(? USING utf8mb4)';

    /**
     * @template TQuery of EloquentBuilder|QueryBuilder
     *
     * @param  TQuery  $query
     * @param  string|EloquentBuilder|QueryBuilder  $name  a column, or a subquery selecting one value per row
     * @return TQuery
     */
    public static function orderBy(EloquentBuilder|QueryBuilder $query, string|EloquentBuilder|QueryBuilder $name, string $direction = 'asc'): EloquentBuilder|QueryBuilder
    {
        $base = self::base($query);
        $connection = $base->getConnection();
        $direction = strtolower($direction) === 'desc' ? 'desc' : 'asc';

        if (is_string($name)) {
            $subject = $base->getGrammar()->wrap($name);
            $bindings = [];
        } else {
            $subject = '('.$name->toSql().')';
            $bindings = $name->getBindings();
        }

        $collation = $connection->getDriverName() === 'sqlite' ? 'NOCASE' : self::collation($connection);
        $collate = $collation === null ? '' : " COLLATE {$collation}";

        return $query->orderByRaw("{$subject}{$collate} {$direction}", $bindings);
    }

    /**
     * @template TQuery of EloquentBuilder|QueryBuilder
     *
     * @param  TQuery  $query
     * @param  string  $term  what the reader typed, matched anywhere in the column with its wildcards taken literally
     * @return TQuery
     */
    public static function whereContains(EloquentBuilder|QueryBuilder $query, string $column, string $term, string $boolean = 'and'): EloquentBuilder|QueryBuilder
    {
        return self::whereMatches($query, $column, self::pattern($term), $boolean);
    }

    /**
     * @template TQuery of EloquentBuilder|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function orWhereContains(EloquentBuilder|QueryBuilder $query, string $column, string $term): EloquentBuilder|QueryBuilder
    {
        return self::whereContains($query, $column, $term, 'or');
    }

    /**
     * `orWhereContains()` for the `body` of a table with a `format`, blind to the separator the editor writes
     * beside a mark, which no reader of a Markdown body sees (one written out in its code is missed too).
     * Only for a term with a digit or a sign in it, since REPLACE nearly doubles what a row costs; of any
     * script, because MySQL takes its `８` or `٨` for the separator's `8`.
     *
     * @template TQuery of EloquentBuilder|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    public static function orWhereBodyContains(EloquentBuilder|QueryBuilder $query, string $term): EloquentBuilder|QueryBuilder
    {
        return self::whereMatches($query, 'body', self::pattern($term), 'or', withoutSeparator: preg_match('/[\p{N}\p{Po}]/u', $term) === 1);
    }

    /**
     * A key per character, the same for two characters that a search takes for one.
     *
     * @param  list<string>  $characters
     * @return array<string, string>
     */
    public static function characterKeys(Connection $connection, array $characters): array
    {
        if ($characters === []) {
            return [];
        }

        if ($connection->getDriverName() === 'sqlite') {
            // strtolower folds ASCII only, as SQLite's LIKE does.
            return array_combine($characters, array_map(strtolower(...), $characters));
        }

        $collation = self::collation($connection);
        $folded = match (true) {
            $connection->getDriverName() === 'mariadb' && $collation !== null => self::mariaDbLowered(self::BOUND, $collation),
            $collation !== null => 'LOWER('.self::BOUND.") COLLATE {$collation}",
            default => 'LOWER(?)',
        };
        $columns = array_map(fn (int $i): string => "HEX(WEIGHT_STRING({$folded})) AS k{$i}", array_keys($characters));

        return array_combine($characters, array_map(strval(...), array_values((array) $connection->selectOne('SELECT '.implode(', ', $columns), $characters))));
    }

    private static function pattern(string $term): string
    {
        return '%'.str_replace([self::ESCAPE, '%', '_'], [self::ESCAPE.self::ESCAPE, self::ESCAPE.'%', self::ESCAPE.'_'], $term).'%';
    }

    /**
     * Private so that no caller hands a typed term to LIKE with its wildcards live.
     *
     * @template TQuery of EloquentBuilder|QueryBuilder
     *
     * @param  TQuery  $query
     * @return TQuery
     */
    private static function whereMatches(EloquentBuilder|QueryBuilder $query, string $column, string $pattern, string $boolean, bool $withoutSeparator = false): EloquentBuilder|QueryBuilder
    {
        $base = self::base($query);
        $subject = $base->getGrammar()->wrap($column);
        $bindings = [$pattern, self::ESCAPE];
        if ($withoutSeparator) {
            $format = $base->getGrammar()->wrap('format');
            $subject = "CASE WHEN {$format} = ? THEN REPLACE({$subject}, ?, '') ELSE {$subject} END";
            $bindings = [BodyFormat::Markdown->value, MarkSeparatorParser::SEPARATOR, ...$bindings];
        }
        $collation = self::collation($base->getConnection());

        [$subject, $term] = match (true) {
            $base->getConnection()->getDriverName() === 'sqlite' => [$subject, '?'],
            $base->getConnection()->getDriverName() === 'mariadb' && $collation !== null => [self::mariaDbLowered($subject, $collation), self::mariaDbLowered(self::BOUND, $collation)],
            $collation !== null => ["LOWER({$subject}) COLLATE {$collation}", 'LOWER(?)'],
            default => ["LOWER({$subject})", 'LOWER(?)'],
        };

        return $query->whereRaw("{$subject} LIKE {$term} ESCAPE ?", $bindings, $boolean);
    }

    /**
     * MariaDB lowers by the operand's collation, and the binary one's case table predates the UCA one;
     * the lowered text is then compared by code point, which is several times cheaper.
     */
    private static function mariaDbLowered(string $operand, string $collation): string
    {
        return "LOWER({$operand} COLLATE {$collation}) COLLATE utf8mb4_bin";
    }

    private static function collation(Connection $connection): ?string
    {
        $collation = $connection->getDriverName() === 'sqlite' ? null : $connection->getConfig('comparison_collation');

        return is_string($collation) && $collation !== '' ? $collation : null;
    }

    private static function base(EloquentBuilder|QueryBuilder $query): QueryBuilder
    {
        return $query instanceof EloquentBuilder ? $query->getQuery() : $query;
    }
}
