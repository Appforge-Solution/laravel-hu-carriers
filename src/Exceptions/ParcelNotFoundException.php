<?php

declare(strict_types=1);

namespace AppForge\HuCarriers\Exceptions;

/**
 * The carrier does not know the parcel. A label printed a few minutes ago can
 * answer this until the carrier indexes it; otherwise the number or the
 * account is wrong.
 */
final class ParcelNotFoundException extends CarrierException {}
