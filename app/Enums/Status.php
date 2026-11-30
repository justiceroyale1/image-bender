<?php

declare(strict_types=1);

namespace App\Enums;

enum Status: string
{
    case Queued = 'queued';
    case Processing = 'processing';
    case Succeeded = 'succeeded';
    case Failed = 'failed';

    public function isTerminal(): bool
    {
        return in_array($this, [self::Succeeded, self::Failed], true);
    }

    /**
     * Returns an array of statuses that are considered "in-flight" (i.e., not yet completed).
     *
     * @return array<string> An array of in-flight status values.
     */
    public static function inFlightStatuses(): array
    {
        return array_map(fn (Status $status) => $status->value, [self::Queued, self::Processing]);
    }

    public function succeeded(): bool
    {
        return $this === self::Succeeded;
    }

    public function failed(): bool
    {
        return $this === self::Failed;
    }
}
