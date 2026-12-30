<?php

namespace App\Jobs;

use App\Services\Email\ReportEmail;
use Illuminate\Support\Str;

use App\Models\ProjectReportPdfExport;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class SendProjectPdfReportUpdatedEmail implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public $tries = 3;
    public $timeout = 120;

    protected $report;

    /**
     * Create a new job instance.
     */
    public function __construct(ProjectReportPdfExport $report)
    {
        $this->report = $report;
    }

    public function handle(): void
    {
        ReportEmail::enqueue($this->report, 'project_report', $this->job?->uuid() ?? (string) Str::uuid());
    }

    public function failed(\Throwable $exception): void
    {
        $this->report->update(['email_status' => 'failed']);
    }
}
