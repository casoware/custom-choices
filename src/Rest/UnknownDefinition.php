<?php

declare( strict_types=1 );

namespace Casoware\CustomChoices\Rest;

use RuntimeException;

/** The path of a request names a definition that does not exist. */
final class UnknownDefinition extends RuntimeException {}
