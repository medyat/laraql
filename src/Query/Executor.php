<?php

declare(strict_types=1);

namespace Medyat\Laraql\Query;

use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Model;
use LogicException;
use Medyat\Laraql\Column\Column;
use Medyat\Laraql\Column\Type;
use Medyat\Laraql\Context;
use Medyat\Laraql\Exceptions\InvalidQueryException;
use Medyat\Laraql\Exceptions\LaraqlException;
use Medyat\Laraql\Filter\Op;
use Medyat\Laraql\Input;
use Medyat\Laraql\Query\Compiler\QueryCompiler;
use Medyat\Laraql\Result\RowFormatter;
use Medyat\Laraql\Source\Option;
use Medyat\Laraql\Source\Source;
use Medyat\Laraql\Support\Raw;
use Medyat\Laraql\Support\Sql;

/**
 * Runs a validated query: rows (with `has_more` from one extra row and the
 * includes attached per parent), a count, or totals per group.
 */
final readonly class Executor
{
    public function __construct(
        private QueryCompiler $compiler,
        private RowFormatter $formatter,
    ) {}

    /** @return array{rows: list<array<string, mixed>>, page: array{number: int, size: int, has_more: bool}} */
    public function rows(Query $query, Context $context): array
    {
        if ($query->match !== null) {
            return $this->matched($query, $context);
        }

        $output = $this->output($query->source, $query->columns, $query->fields, $context);
        $input = new Input($context, $query->params, $this->ids($output));
        $select = $this->select($query->columns, $output, $query->filters, $query->sort, [
            ...array_map(
                fn (IncludeQuery $include): Column => $this->localKey($query->source, $query->columns, $include),
                array_values($query->include),
            ),
            ...$this->searchedOnOuter($query, $context),
        ]);

        $models = $this->compiler
            ->build($query->source, $query->columns, $select, $query->filters, $query->sort, $query->searchTokens, $query->options, $input)
            ->offset($query->page->offset())
            ->limit($query->page->size + 1)
            ->get();

        $hasMore = $models->count() > $query->page->size;
        $models = $models->take($query->page->size);

        $rows = $this->formatAll($models, $output, $query->source, $query->options, $input);
        $this->attachIncludes($rows, $models, $query->source, $query->columns, $query->include, $context);

        return [
            'rows' => $rows,
            'page' => ['number' => $query->page->number, 'size' => $query->page->size, 'has_more' => $hasMore],
        ];
    }

    /**
     * A match query: every text compared with every match column in one query,
     * then each text keeps the rows of the first column that matched it.
     *
     * @return array{rows: list<array<string, mixed>>, page: array{number: int, size: int, has_more: bool}, matches: array<string, list<mixed>>}
     */
    private function matched(Query $query, Context $context): array
    {
        $texts = $query->match ?? [];
        $values = array_map(fn (MatchColumn $match): array => $match->values($texts), $query->matchColumns);
        $compared = [];

        foreach ($query->matchColumns as $i => $match) {
            if ($values[$i] !== []) {
                $compared[] = [$match->column, array_values(array_unique($values[$i]))];
            }
        }

        $key = $query->columns[$query->source->key()];
        $output = $this->output($query->source, $query->columns, $query->fields, $context);
        $input = new Input($context, $query->params, $this->ids($output));
        $models = new Collection;
        $hasMore = false;

        if ($compared !== []) {
            $select = $this->select($query->columns, $output, $query->filters, $query->sort, [
                ...array_map(fn (IncludeQuery $include): Column => $this->localKey($query->source, $query->columns, $include), array_values($query->include)),
                ...$this->searchedOnOuter($query, $context),
                ...array_column($compared, 0),
            ]);
            $models = $this->compiler
                ->build($query->source, $query->columns, $select, $query->filters, $query->sort, $query->searchTokens, $query->options, $input, $compared)
                ->limit($query->page->size + 1)
                ->get();
            $hasMore = $models->count() > $query->page->size;
            $models = $models->take($query->page->size);
        }

        $matches = [];
        $used = [];

        foreach ($texts as $text) {
            $matches[$text] = [];

            foreach ($query->matchColumns as $i => $match) {
                if (! isset($values[$i][$text])) {
                    continue;
                }

                $hits = $models->filter(fn (Model $model): bool => Raw::string($model->getAttribute($match->column->alias())) === $values[$i][$text]);

                if ($hits->isNotEmpty()) {
                    foreach ($hits as $model) {
                        $used[spl_object_id($model)] = true;
                        $matches[$text][] = $model->getAttribute($key->alias());
                    }

                    break;
                }
            }
        }

        $models = $models->filter(fn (Model $model): bool => isset($used[spl_object_id($model)]))->values();
        $rows = [];

        if ($models->isNotEmpty()) {
            $rows = $this->formatAll($models, $output, $query->source, $query->options, $input);
            $this->attachIncludes($rows, $models, $query->source, $query->columns, $query->include, $context);
            $keys = array_column($rows, $key->id);
            $byRaw = array_combine(array_map(fn (Model $model): string => Raw::string($model->getAttribute($key->alias())), $models->all()), $keys);
            $matches = array_map(fn (array $raw): array => array_map(fn (mixed $value): mixed => $byRaw[Raw::string($value)], $raw), $matches);
        }

        return [
            'rows' => $rows,
            'page' => ['number' => 1, 'size' => $query->page->size, 'has_more' => $hasMore],
            'matches' => $matches,
        ];
    }

    public function count(Query $query, Context $context): int
    {
        $select = $this->select($query->columns, [$query->columns[$query->source->key()]], $query->filters, [], $this->searchedOnOuter($query, $context));

        return $this->compiler
            ->build($query->source, $query->columns, $select, $query->filters, [], $query->searchTokens, $query->options, new Input($context, $query->params))
            ->count();
    }

    /**
     * Totals over the same sub-query a rows query reads: the outer query groups
     * the aliases and adds them up, so filters, scope and options match the list.
     *
     * @return array{groups: list<array{key: array<string, mixed>, count: int, sum: array<string, mixed>}>}
     */
    public function aggregate(Query $query, Context $context): array
    {
        $groups = $query->group;

        // A money total kept in several currencies is never added across them: its currency column joins the key.
        foreach ($query->sum as $column) {
            $currency = $column->currency === null ? null : ($query->columns[$column->currency] ?? null);

            if ($currency !== null && ! in_array($currency->id, array_map(fn (Group $group): string => $group->column->id, $groups), true)) {
                $groups[] = new Group($currency);
            }
        }

        // The key keeps the sub-query's select list non-empty when every summed column was skipped.
        $select = $this->select($query->columns, [$query->columns[$query->source->key()], ...array_map(fn (Group $group): Column => $group->column, $groups), ...$query->sum], $query->filters, [], $this->searchedOnOuter($query, $context));
        $outer = $this->compiler
            ->build($query->source, $query->columns, $select, $query->filters, [], $query->searchTokens, $query->options, new Input($context, $query->params))
            ->toBase()
            ->reorder();

        $grammar = $outer->getGrammar();
        $driver = $query->source->newModel()->getConnection()->getDriverName();
        $columns = [];

        foreach ($groups as $i => $group) {
            $columns[] = Sql::raw($this->bucket($group, $grammar->wrap($group->column->alias()), $driver, $context)." as g{$i}");
        }

        $columns[] = Sql::raw('count(*) as laraql_count');

        foreach ($query->sum as $i => $column) {
            $columns[] = Sql::raw('coalesce(sum('.$grammar->wrap($column->alias()).'), 0) as s'.$i);
        }

        $outer->select($columns);

        if ($groups !== []) {
            // Positions, not expressions: the bucket SQL is written once and PostgreSQL matches GROUP BY to it exactly.
            $outer->groupBy(Sql::raw(implode(', ', range(1, count($groups)))));
        }

        // Ordered one level up, where `g0 is null` reads the output names on every database: empty keys last.
        $ordered = $outer->newQuery()->fromSub($outer, 'laraql_groups');

        foreach (array_keys($groups) as $i) {
            $ordered->orderBy(Sql::raw("g{$i} is null"))->orderBy("g{$i}");
        }

        $max = config('laraql.limits.groups');
        $max = is_int($max) ? $max : PHP_INT_MAX;
        $rows = $ordered->limit(min($max, PHP_INT_MAX - 1) + 1)->get();

        if ($rows->count() > $max) {
            throw new InvalidQueryException(['group' => [LaraqlException::message('limit_exceeded', ['field' => 'group', 'max' => $max])]]);
        }

        return ['groups' => array_values($rows->map(function (object $row) use ($groups, $query): array {
            $values = (array) $row;
            $key = [];
            $sum = [];

            foreach ($groups as $i => $group) {
                $value = $values["g{$i}"];
                $key[$group->column->id] = $group->by === null ? $this->formatter->value($group->column, $value) : $value;
            }

            foreach ($query->sum as $i => $column) {
                $sum[$column->id] = $this->formatter->value($column, $values["s{$i}"]);
            }

            return ['key' => $key, 'count' => is_numeric($values['laraql_count']) ? (int) $values['laraql_count'] : 0, 'sum' => $sum];
        })->all())];
    }

    /**
     * SQL for a group key: the column itself, or its local day / month as text.
     * Datetimes are stored in UTC and bucketed in the request timezone.
     */
    private function bucket(Group $group, string $column, string $driver, Context $context): string
    {
        if ($group->by === null) {
            return $column;
        }

        $datetime = $group->column->type === Type::Datetime;

        return match ($driver) {
            'pgsql' => sprintf(
                "to_char(%s, '%s')",
                $datetime ? "({$column} at time zone 'UTC') at time zone '".str_replace("'", "''", $context->timezone)."'" : $column,
                $group->by === 'day' ? 'YYYY-MM-DD' : 'YYYY-MM',
            ),
            // shortcut: MySQL needs its zone tables and SQLite has none, so both apply the offset in effect now to every row; wrong across a DST change, upgrade to named zones when such a tenant appears.
            'mysql', 'mariadb' => sprintf(
                "date_format(%s, '%s')",
                $datetime ? "convert_tz({$column}, '+00:00', '".$context->now->setTimezone($context->timezone)->format('P')."')" : $column,
                $group->by === 'day' ? '%Y-%m-%d' : '%Y-%m',
            ),
            'sqlite' => sprintf(
                "strftime('%s', %s%s)",
                $group->by === 'day' ? '%Y-%m-%d' : '%Y-%m',
                $column,
                $datetime ? ", '".($context->now->setTimezone($context->timezone)->getOffset() / 60)." minutes'" : '',
            ),
            default => throw new LogicException("Grouping by {$group->by} is not supported on [{$driver}]."),
        };
    }

    /**
     * Searchable columns the outer query searches by alias: once one of them is an expression, the
     * search cannot be pushed down (QueryCompiler::build()), so the sub-query must select them all.
     *
     * @return list<Column>
     */
    private function searchedOnOuter(Query $query, Context $context): array
    {
        if ($query->searchTokens === []) {
            return [];
        }

        $searchable = $query->source->searchableColumns($query->columns, $context);

        return array_all($searchable, fn (Column $column): bool => $column->pushable()) ? [] : $searchable;
    }

    /**
     * @param  list<Column>  $columns
     * @return list<string>
     */
    private function ids(array $columns): array
    {
        return array_map(fn (Column $column): string => $column->id, $columns);
    }

    /**
     * Output columns: the key first, then the requested fields (or every column the user may see).
     *
     * @param  array<string, Column>  $columns
     * @param  list<Column>|null  $fields
     * @return list<Column>
     */
    private function output(Source $source, array $columns, ?array $fields, Context $context): array
    {
        $output = [$columns[$source->key()]];

        foreach ($fields ?? array_filter($columns, fn (Column $column): bool => $column->visible($context)) as $column) {
            if ($column->id !== $source->key()) {
                $output[] = $column;
            }
        }

        return $output;
    }

    /**
     * Columns the sub-query must expose: output + filtered + sorted + relation keys + those marked `always()`, each once.
     *
     * @param  array<string, Column>  $columns
     * @param  list<Column>  $output
     * @param  list<Condition>  $filters
     * @param  list<Sort>  $sort
     * @param  list<Column>  $extra
     * @return list<Column>
     */
    private function select(array $columns, array $output, array $filters, array $sort, array $extra): array
    {
        $always = array_values(array_filter($columns, fn (Column $column): bool => $column->always));
        $byId = [];

        foreach ([...$output, ...array_map(fn (Condition $c): Column => $c->column, $filters), ...array_map(fn (Sort $s): Column => $s->column, $sort), ...$extra, ...$always] as $column) {
            $byId[$column->id] ??= $column;
        }

        return array_values($byId);
    }

    /**
     * @param  Collection<int, Model>  $models
     * @param  list<Column>  $output
     * @param  list<string>  $options
     * @return list<array<string, mixed>>
     */
    private function formatAll(Collection $models, array $output, Source $source, array $options, Input $input): array
    {
        $source->prepare($models, $input);
        $decorators = $source->decorators();

        foreach ($options as $name) {
            $option = $source->options()[$name];

            if ($option->kind === Option::DECORATE && $option->decorator !== null) {
                $decorators[] = $option->decorator;
            }
        }

        return array_values($models->map(fn (Model $model): array => $this->formatter->format($model, $output, $decorators, $input))->all());
    }

    /**
     * Loads every include with one query per relation and nests the related
     * rows under the relation key, `limit` per parent.
     *
     * shortcut: the per-parent limit is applied in PHP after fetching every
     * related row of the page; switch to a window function (ROW_NUMBER OVER
     * PARTITION BY) when parents × related rows grows large.
     *
     * @param  list<array<string, mixed>>  $rows
     * @param  Collection<int, Model>  $models
     * @param  array<string, Column>  $columns
     * @param  array<string, IncludeQuery>  $includes
     */
    private function attachIncludes(array &$rows, Collection $models, Source $source, array $columns, array $includes, Context $context): void
    {
        foreach ($includes as $include) {
            $localKey = $this->localKey($source, $columns, $include);
            $foreignKey = $include->columns[$include->relation->foreignKey]
                ?? throw new LogicException("Relation [{$include->name}] of source [{$source->name()}] points at undeclared column [{$include->relation->foreignKey}].");

            $parentKeys = $models->map(fn (Model $model): mixed => $model->getAttribute($localKey->alias()))->filter()->unique()->values()->all();
            $output = $this->output($include->source, $include->columns, $include->fields, $context);
            $input = new Input($context, [], $this->ids($output));
            $filters = [...$include->filters, new Condition($foreignKey, Op::In, $parentKeys)];
            $select = $this->select($include->columns, $output, $filters, $include->sort, [
                $foreignKey,
                ...array_map(fn (IncludeQuery $nested): Column => $this->localKey($include->source, $include->columns, $nested), array_values($include->include)),
            ]);

            $related = $parentKeys === []
                ? new Collection
                : $this->compiler->build($include->source, $include->columns, $select, $filters, $include->sort, [], [], $input)->get();

            $grouped = $related->groupBy(fn (Model $model): string => Raw::string($model->getAttribute($foreignKey->alias())));

            foreach ($models->values() as $i => $model) {
                $parent = Raw::string($model->getAttribute($localKey->alias()));
                /** @var Collection<int, Model> $children */
                $children = ($grouped[$parent] ?? new Collection)->take($include->limit)->values();
                $childRows = $this->formatAll($children, $output, $include->source, [], $input);
                $this->attachIncludes($childRows, $children, $include->source, $include->columns, $include->include, $context);
                $rows[$i][$include->name] = $childRows;
            }
        }
    }

    /** @param  array<string, Column>  $columns */
    private function localKey(Source $source, array $columns, IncludeQuery $include): Column
    {
        $id = $include->relation->localKey ?? $source->key();

        return $columns[$id]
            ?? throw new LogicException("Relation [{$include->name}] of source [{$source->name()}] uses undeclared local key [{$id}].");
    }
}
