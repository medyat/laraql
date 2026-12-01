<?php

declare(strict_types=1);

namespace Medyat\Laraql\Query;

use Medyat\Laraql\Column\Column;

/** One group column of an aggregate query; `by` buckets a date or datetime by day or month. */
final readonly class Group
{
    /** @param  'day'|'month'|null  $by */
    public function __construct(
        public Column $column,
        public ?string $by = null,
    ) {}
}
