<?php

namespace Pupils\Components\Services\Dates;

use Viewi\Builder\Attributes\GlobalEntry;
use Viewi\DI\Singleton;

/** Template-wide date functions, in the signed-in person's time zone (UserClock). */
#[Singleton]
class DateHelper
{
    public function __construct(private UserClock $clock) {}

    /** A microsecond timestamp as a day. */
    #[GlobalEntry]
    public function formatDate(int $micros)
    {
        return $this->clock->dateMicros('Y-m-d', $micros);
    }

    /** A microsecond timestamp as a day people read: "Jun 22, 2026" (member pages; formatDate stays ISO for admin lists). */
    #[GlobalEntry]
    public function formatDay(int $micros)
    {
        return $this->clock->dateMicros('M j, Y', $micros);
    }

    /** Admin lists: to the second, so events can be lined up against each other. */
    #[GlobalEntry]
    public function formatDateTime(int $micros)
    {
        return $this->clock->dateMicros('Y-m-d H:i:s', $micros);
    }
}
