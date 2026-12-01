<?php

declare(strict_types=1);

namespace Medyat\Laraql\Query;

use Medyat\Laraql\Column\Column;
use Medyat\Laraql\Source\Source;

/** A validated query, ready to compile. Built only by the Validator. */
final readonly class Query
{
    /**
     * @param  array<string, Column>  $columns  The source's columns for this request
     * @param  'rows'|'count'|'aggregate'  $kind
     * @param  list<Column>|null  $fields  null = every column of the source
     * @param  list<Condition>  $filters
     * @param  list<Sort>  $sort
     * @param  list<string>  $searchTokens
     * @param  array<string, IncludeQuery>  $include
     * @param  list<string>  $options
     * @param  array<string, mixed>  $params  Validated values keyed by the declared param names
     * @param  list<string>  $ignored  Request paths of unknown columns skipped in fields and sort
     * @param  list<string>|null  $match  Texts to resolve; null = not a match query
     * @param  list<MatchColumn>  $matchColumns  The source's visible match columns, in priority order
     * @param  list<Column>  $sum  Columns an aggregate query adds up
     * @param  list<Group>  $group  Columns an aggregate query groups by, in key order
     */
    public function __construct(
        public Source $source,
        public array $columns,
        public string $kind,
        public ?array $fields,
        public array $filters,
        public array $sort,
        public Page $page,
        public array $searchTokens,
        public array $include,
        public array $options,
        public array $params,
        public array $ignored = [],
        public ?array $match = null,
        public array $matchColumns = [],
        public array $sum = [],
        public array $group = [],
    ) {}
}
