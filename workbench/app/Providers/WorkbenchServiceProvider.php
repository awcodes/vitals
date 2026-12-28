<?php

declare(strict_types=1);

namespace Workbench\App\Providers;

use Awcodes\Vitals\Models\Monitor;
use Awcodes\Vitals\Support\TimedUptimeCheckRequest;
use Illuminate\Support\ServiceProvider;
use Workbench\App\Policies\MonitorPolicy;

class WorkbenchServiceProvider extends ServiceProvider
{
    /**
     * The uptime-monitor settings the installation docs ask a consuming app
     * to set in config/uptime-monitor.php, and the self-service policy.
     */
    public function register(): void
    {
        config([
            'vitals.policy' => MonitorPolicy::class,
            'uptime-monitor.monitor_model' => Monitor::class,
            'uptime-monitor.actions.send_uptime_check_request' => TimedUptimeCheckRequest::class,
            'uptime-monitor.notifications.resend_uptime_check_failed_notification_every_minutes' => 0,
        ]);
    }
}
