<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Medyat\Laraql\Column\Column;
use Medyat\Laraql\Context;
use Medyat\Laraql\Query\Executor;
use Medyat\Laraql\Query\Validator;
use Medyat\Laraql\Source\Source;
use Workbench\App\Models\Warehouse;

uses(RefreshDatabase::class);

/** @return array{list<string>, list<mixed>} codes of the matching rows, bindings of the query */
function emptyFilter(string $column, string $op): array
{
    $source = new class extends Source
    {
        public function name(): string
        {
            return 'probe';
        }

        public function model(): string
        {
            return Warehouse::class;
        }

        public function columns(Context $context): array
        {
            return [Column::id('id'), Column::string('code'), Column::string('name')];
        }
    };
    $context = new Context('UTC', CarbonImmutable::now());
    $query = app(Validator::class)->validate(['source' => 'probe', 'fields' => ['code'], 'filters' => [['column' => $column, 'op' => $op]]], $source, $context);

    DB::enableQueryLog();
    $rows = app(Executor::class)->rows($query, $context)['rows'];

    return [array_column($rows, 'code'), DB::getQueryLog()[0]['bindings']];
}

beforeEach(function (): void {
    Warehouse::query()->forceCreate(['id' => (string) Str::uuid(), 'is_active' => true, 'code' => 'A', 'name' => '']);
    Warehouse::query()->forceCreate(['id' => (string) Str::uuid(), 'is_active' => true, 'code' => 'B', 'name' => 'Main']);
});

// PostgreSQL rejects '' for a uuid column (22P02); SQLite accepts it, so the bindings are checked too.
it('never compares an id with an empty text', function (string $op, int $count): void {
    [$codes, $bindings] = emptyFilter('id', $op);

    expect($codes)->toHaveCount($count);
    expect($bindings)->not->toContain('');
})->with(['is_empty' => ['is_empty', 0], 'is_not_empty' => ['is_not_empty', 2]]);

it('counts an empty text as empty', function (string $op, string $code): void {
    expect(emptyFilter('name', $op)[0])->toBe([$code]);
})->with(['is_empty' => ['is_empty', 'A'], 'is_not_empty' => ['is_not_empty', 'B']]);
