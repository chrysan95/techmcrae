<?php

namespace App\Providers;

use App\Models\Employee;
use Illuminate\Support\Facades\DB;

use Illuminate\Support\ServiceProvider;
use Spatie\Prometheus\Collectors\Horizon\CurrentMasterSupervisorCollector;
use Spatie\Prometheus\Collectors\Horizon\CurrentProcessesPerQueueCollector;
use Spatie\Prometheus\Collectors\Horizon\CurrentWorkloadCollector;
use Spatie\Prometheus\Collectors\Horizon\FailedJobsPerHourCollector;
use Spatie\Prometheus\Collectors\Horizon\HorizonStatusCollector;
use Spatie\Prometheus\Collectors\Horizon\JobsPerMinuteCollector;
use Spatie\Prometheus\Collectors\Horizon\RecentJobsCollector;
use Spatie\Prometheus\Collectors\Queue\QueueDelayedJobsCollector;
use Spatie\Prometheus\Collectors\Queue\QueueOldestPendingJobCollector;
use Spatie\Prometheus\Collectors\Queue\QueuePendingJobsCollector;
use Spatie\Prometheus\Collectors\Queue\QueueReservedJobsCollector;
use Spatie\Prometheus\Collectors\Queue\QueueSizeCollector;
use Spatie\Prometheus\Facades\Prometheus;

class PrometheusServiceProvider extends ServiceProvider
{
    public function register()
    {
        $today = fn () => now('Asia/Jakarta')->toDateString();

        Prometheus::addGauge('Employees total')
            ->helpText('Number of employee accounts')
            ->value(fn () => Employee::where('role', 'employee')->count());

        Prometheus::addGauge('Admins total')
            ->helpText('Number of admin accounts')
            ->value(fn () => Employee::where('role', 'admin')->count());

        Prometheus::addGauge('Pending leave requests')
            ->helpText('Leave requests waiting for admin action')
            ->value(fn () => DB::table('leave_requests')->where('status', 'Pending')->count());

        Prometheus::addGauge('Employees on leave today')
            ->helpText('Employees with approved leave covering today')
            ->value(fn () => DB::table('leave_requests')
                ->where('status', 'Approved')
                ->whereDate('leave_from', '<=', $today())
                ->whereDate('leave_to', '>=', $today())
                ->distinct()
                ->count('employee_id'));

        Prometheus::addGauge('Checked in today WFO')
            ->helpText('Employees who checked in today from the office')
            ->value(fn () => DB::table('attendances')
                ->whereDate('attendance_date', $today())
                ->where('status', 'Check In')
                ->where('type', 'WFO')
                ->count());
        
        Prometheus::addGauge('Flagged attendances today')
            ->helpText('Clock-ins/outs today that passed face check but were flagged for review')
            ->value(fn () => DB::table('attendances')
                ->whereDate('attendance_date', $today())
                ->where('flagged', true)
                ->count());

        Prometheus::addGauge('Registered faces')
            ->helpText('Employees with a face enrolled in the vector store')
            ->value(fn () => DB::table('face_embeddings')->distinct()->count('employee_id'));

        Prometheus::addGauge('Checked in today WFH')
            ->helpText('Employees who checked in today from home')
            ->value(fn () => DB::table('attendances')
                ->whereDate('attendance_date', $today())
                ->where('status', 'Check In')
                ->where('type', 'WFH')
                ->count());
    }

    public function registerHorizonCollectors(): self
    {
        Prometheus::registerCollectorClasses([
            CurrentMasterSupervisorCollector::class,
            CurrentProcessesPerQueueCollector::class,
            CurrentWorkloadCollector::class,
            FailedJobsPerHourCollector::class,
            HorizonStatusCollector::class,
            JobsPerMinuteCollector::class,
            RecentJobsCollector::class,
        ]);

        return $this;
    }

    public function registerQueueCollectors(array $queues = [], ?string $connection = null): self
    {
        Prometheus::registerCollectorClasses([
            QueueSizeCollector::class,
            QueuePendingJobsCollector::class,
            QueueDelayedJobsCollector::class,
            QueueReservedJobsCollector::class,
            QueueOldestPendingJobCollector::class,
        ], compact('connection', 'queues'));

        return $this;
    }
}
