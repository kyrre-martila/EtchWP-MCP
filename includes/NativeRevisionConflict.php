<?php

declare(strict_types=1);

namespace EtchWpMcp;

use InvalidArgumentException;

/** Internal typed conflict; no public executor or exception messages parsed for state. */
final class NativeRevisionConflict extends InvalidArgumentException
{
    public function __construct(public readonly string $revision)
    {
        parent::__construct('Native resource revision conflict.');
    }
}
