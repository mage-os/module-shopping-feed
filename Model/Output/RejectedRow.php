<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Model\Output;

/** A mapped row a modifier rejected; kept apart from column data so no column name can collide with it. */
class RejectedRow
{
    /** @var array<string|int, mixed> The mapped values, for the identifier in the log */
    public readonly array $row;

    /** @var string */
    public readonly string $reason;

    /**
     * Keep the rejected row with its reason.
     *
     * @param array $row
     * @phpstan-param array<string|int, mixed> $row
     * @param string $reason
     */
    public function __construct(array $row, string $reason)
    {
        $this->row = $row;
        $this->reason = $reason;
    }
}
