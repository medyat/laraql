<?php

declare(strict_types=1);

use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Medyat\Laraql\Column\Column;
use Medyat\Laraql\Context;
use Medyat\Laraql\Exceptions\InvalidQueryException;
use Medyat\Laraql\Query\Executor;
use Medyat\Laraql\Query\Validator;
use Medyat\Laraql\Source\Source;
use Workbench\App\Models\Order;
use Workbench\Database\Seeders\DatabaseSeeder;

uses(RefreshDatabase::class);

/** The dataset has no per-row currency, so `customer` stands in for one here. */
function aggregateSource(): Source
{
    return new class extends Source
    {
        public function name(): string
        {
            return 'probe';
        }

        public function model(): string
        {
            return Order::class;
        }

        public function columns(Context $context): array
        {
            return [
                Column::int('id'),
                Column::string('customer'),
                Column::select('status', ['draft', 'released', 'done'])->groupable(),
                Column::money('gross_total', 'customer')->summable(),
                Column::money('hidden_total')->from('gross_total')->summable()->visibleWhen(fn (): bool => false),
            ];
        }
    };
}

/** @return array<string, mixed> */
function runAggregate(array $raw): array
{
    $context = new Context('UTC', CarbonImmutable::now());
    $query = app(Validator::class)->validate(['source' => 'probe', 'kind' => 'aggregate'] + $raw, aggregateSource(), $context);

    return app(Executor::class)->aggregate($query, $context) + ['ignored' => $query->ignored];
}

beforeEach(fn () => $this->seed(DatabaseSeeder::class));

it('never adds a money column across the currencies its currency column holds', function (): void {
    $groups = runAggregate(['sum' => ['gross_total']])['groups'];

    expect($groups)->toHaveCount(5)
        ->and($groups[2])->toBe(['key' => ['customer' => 'Ege Tarim Makine'], 'count' => 2, 'sum' => ['gross_total' => '5350.00']]);
});

it('puts the currency column after the requested group columns', function (): void {
    $groups = runAggregate(['sum' => ['gross_total'], 'group' => [['column' => 'status']]])['groups'];

    expect(array_keys($groups[0]['key']))->toBe(['status', 'customer']);
});

it('skips a hidden summable column like an unknown one', function (): void {
    $result = runAggregate(['sum' => ['hidden_total']]);

    expect($result['groups'])->toBe([['key' => [], 'count' => 6, 'sum' => []]])
        ->and($result['ignored'])->toBe(['sum.0']);
});

it('rejects more groups than the limit instead of cutting them', function (): void {
    config(['laraql.limits.groups' => 2]);

    runAggregate(['group' => [['column' => 'status']]]);
})->throws(InvalidQueryException::class);

it('lets only numbers be summed and only plain values be grouped', function (): void {
    expect(fn () => Column::string('customer')->summable())->toThrow(LogicException::class)
        ->and(fn () => Column::percentage('rate')->summable())->toThrow(LogicException::class)
        ->and(fn () => Column::text('note')->groupable())->toThrow(LogicException::class)
        ->and(fn () => Column::money('total')->groupable())->toThrow(LogicException::class);
});
