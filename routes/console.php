<?php

use App\Services\ScheduleCoverageBalancer;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command(
    'schedule:balance-coverage {academic_year} {semester_type} {--apply}',
    function (ScheduleCoverageBalancer $balancer): void {
        $apply = (bool) $this->option('apply');
        $report = $balancer->rebalance(
            (string) $this->argument('academic_year'),
            (string) $this->argument('semester_type'),
            $apply,
        );

        $this->table(
            ['Metric', 'Value'],
            [
                ['Blocks inspected', $report['blocks']],
                ['Blocks to change', $report['changed_blocks']],
                ['Groups affected', $report['changed_groups']],
                ['Blocks skipped as ambiguous', $report['skipped_blocks']],
                ['Lecture over plan before', $report['lecture_over_plan_before']],
                ['Lecture over plan after', $report['lecture_over_plan_after']],
                ['Exercise over plan before', $report['exercise_over_plan_before']],
                ['Exercise over plan after', $report['exercise_over_plan_after']],
                ['Applied', $apply ? 'yes' : 'no (preview)'],
            ],
        );
    },
)->purpose('Balance placed lecture, exercise, and self-study hours');
