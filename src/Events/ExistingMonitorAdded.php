<?php

declare(strict_types=1);

namespace Awcodes\Vitals\Events;

use Awcodes\Vitals\Models\Monitor;

/**
 * Someone added a site that was already monitored, so the monitor was put in
 * their groups instead of being created again.
 */
final readonly class ExistingMonitorAdded
{
    /** @param  list<int>  $groupKeys  The groups the monitor was added to. */
    public function __construct(
        public Monitor $monitor,
        public array $groupKeys,
    ) {}
}
