<?php

declare(strict_types=1);

namespace MageOS\ShoppingFeed\Test\Unit\Model;

/**
 * Current time for the date() and time() overrides in _files/global_mock_functions.php; null is the real time.
 */
class FrozenClock
{
    /** @var int|null */
    public static ?int $now = null;
}
