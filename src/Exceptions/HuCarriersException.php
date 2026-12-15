<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Exceptions;

use RuntimeException;

/**
 * Every exception this package throws extends this class, so one catch block
 * is enough when the exact reason does not matter.
 */
class HuCarriersException extends RuntimeException {}
