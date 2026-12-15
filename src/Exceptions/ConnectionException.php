<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Exceptions;

/**
 * The carrier could not be reached (DNS, TLS, timeout). For a write call the
 * outcome is unknown: the carrier may or may not have created the parcel.
 */
final class ConnectionException extends HuCarriersException {}
