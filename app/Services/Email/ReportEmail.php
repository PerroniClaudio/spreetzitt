<?php

namespace App\Services\Email;

use App\Http\Controllers\FileUploadController;
use App\Mail\ProjectReportUpdatedNotification;
use App\Mail\ReportUpdatedNotification;
use App\Models\EmailDelivery;
use App\Models\ProjectReportPdfExport;
use App\Models\TicketReportPdfExport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ReportEmail
{
    public const MODELS = [
        'ticket_report' => TicketReportPdfExport::class,
        'project_report' => ProjectReportPdfExport::class,
    ];

    public static function enqueue(TicketReportPdfExport|ProjectReportPdfExport $report, string $kind, string $batch): void
    {
        DB::transaction(function () use ($report, $kind, $batch) {
            $report->refresh();

            if (! self::isAvailable($report)) {
                $report->update(['email_status' => 'failed']);

                return;
            }

            $recipients = $report->company?->users()
                ->where('is_company_admin', true)->where('is_deleted', false)->get();

            if (! $recipients || $recipients->isEmpty()) {
                $report->update(['email_status' => 'failed']);

                return;
            }

            foreach ($recipients as $recipient) {
                $message = $kind === 'ticket_report' ? new ReportUpdatedNotification($report) : new ProjectReportUpdatedNotification($report);
                TrackedEmail::enqueue($recipient->email, $message, $kind, [
                    'source_id' => $report->id,
                    'company_id' => $report->company_id,
                    'user_id' => $recipient->id,
                    'batch_key' => $batch,
                    'event_key' => $batch,
                    'company_visible' => true,
                ]);
            }
        });
    }

    private static function isAvailable(TicketReportPdfExport|ProjectReportPdfExport $report): bool
    {
        return ! $report->is_preview && $report->is_generated && $report->is_approved_billing && $report->send_email && $report->file_path &&
            Storage::disk(FileUploadController::getStorageDisk())
                ->exists(FileUploadController::storagePathPrefix().$report->file_path);
    }

    public static function isCurrent(EmailDelivery $delivery): bool
    {
        return EmailDelivery::where('kind', $delivery->kind)->where('source_id', $delivery->source_id)
            ->latest('id')->value('batch_key') === $delivery->batch_key;
    }

    public static function currentRecipient(EmailDelivery $delivery): ?string
    {
        $report = self::MODELS[$delivery->kind]::find($delivery->source_id);
        if (! $report || ! self::isCurrent($delivery) || ! self::isAvailable($report)) {
            return null;
        }

        return $report->company?->users()->whereKey($delivery->user_id)->where('is_deleted', false)
            ->where('is_company_admin', true)->value('users.email');
    }

    public static function canDeliver(EmailDelivery $delivery): bool
    {
        return strcasecmp(self::currentRecipient($delivery) ?? '', $delivery->recipient) === 0;
    }

    public static function updateLegacyStatus(EmailDelivery $delivery): void
    {
        if (! isset(self::MODELS[$delivery->kind]) || ! self::isCurrent($delivery)) {
            return;
        }

        $states = EmailDelivery::where('batch_key', $delivery->batch_key)->pluck('status');
        $pending = $states->intersect(['pending', 'sending', 'retrying'])->isNotEmpty();
        $success = $states->diff(['accepted', 'delivered'])->isEmpty();
        $values = ['email_status' => $pending ? 'pending' : ($success ? 'sent' : 'failed')];
        if (in_array($delivery->status, ['accepted', 'delivered'], true)) {
            $values['last_email_sent_at'] = now();
        }

        self::MODELS[$delivery->kind]::whereKey($delivery->source_id)->update($values);
    }
}
