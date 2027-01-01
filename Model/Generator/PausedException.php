<?php
/**
 * Copyright © Mage-OS. All rights reserved.
 * Licensed under the Open Software License version 3.0. See LICENSE.txt.
 */
declare(strict_types=1);

namespace MageOS\ShoppingFeed\Model\Generator;

/**
 * Ends a batch whose progress is saved in the queue, so the next worker resumes it.
 *
 * This is the only exception that does not fail the generation.
 */
class PausedException extends \MageOS\ShoppingFeed\Model\Exception
{
}
