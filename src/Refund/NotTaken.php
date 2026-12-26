<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Refund;

use RuntimeException;

/** WooCommerce does not count these units of an item as taken from stock any more. */
final class NotTaken extends RuntimeException {}
