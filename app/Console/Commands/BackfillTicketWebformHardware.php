<?php

namespace App\Console\Commands;

use App\Models\Ticket;
use App\Models\TypeFormFields;
use App\Support\TicketWebformMetadata;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

class BackfillTicketWebformHardware extends Command
{
    protected $signature = 'tickets:backfill-webform-hardware
                            {--dry-run : Mostra le corrispondenze senza scrivere}
                            {--chunk=200 : Numero di ticket letti per blocco}';

    protected $description = 'Registra i campi Hardware identificabili nei webform storici prima di modificare le definizioni';

    public function handle(): int
    {
        $chunkSize = filter_var($this->option('chunk'), FILTER_VALIDATE_INT, [
            'options' => ['min_range' => 1, 'max_range' => 1000],
        ]);
        if ($chunkSize === false) {
            $this->error('La dimensione del blocco deve essere un intero tra 1 e 1000.');

            return self::INVALID;
        }

        $dryRun = $this->option('dry-run');
        $lastTicketId = Ticket::query()->max('id');
        $tickets = Ticket::query()->where('id', '<=', $lastTicketId ?? 0);
        $total = (clone $tickets)->count();
        $processed = 0;
        $matched = 0;
        $updated = 0;
        $alreadyPopulated = 0;
        $changed = 0;

        $this->info(sprintf('%s — ticket da esaminare: %d', $dryRun ? 'Simulazione' : 'Aggiornamento', $total));

        $tickets->select(['id', 'type_id'])->chunkById($chunkSize, function ($batch) use (
            $total, $dryRun, &$processed, &$matched, &$updated, &$alreadyPopulated, &$changed
        ) {
            $hardwareFieldsByType = TypeFormFields::query()
                ->where('field_type', 'hardware')
                ->whereIn('ticket_type_id', $batch->pluck('type_id')->unique())
                ->get(['ticket_type_id', 'field_label'])
                ->groupBy('ticket_type_id');

            $firstMessageIds = DB::table('ticket_messages')
                ->selectRaw('MIN(id)')
                ->whereIn('ticket_id', $batch->modelKeys())
                ->groupBy('ticket_id');

            $messages = DB::table('ticket_messages')
                ->whereIn('id', $firstMessageIds)
                ->get(['id', 'ticket_id', 'message', 'webform_metadata'])
                ->keyBy('ticket_id');

            foreach ($batch as $ticket) {
                $processed++;
                $message = $messages->get($ticket->id);
                if ($message?->webform_metadata !== null) {
                    $alreadyPopulated++;

                    continue;
                }

                $hardwareFields = $hardwareFieldsByType->get($ticket->type_id);
                if (! $message || ! $hardwareFields) {
                    continue;
                }

                $answers = json_decode($message->message ?? '');
                if (! is_object($answers)) {
                    continue;
                }

                $metadata = TicketWebformMetadata::fromMessageData($answers, $hardwareFields->pluck('field_label'));
                if ($metadata === null) {
                    continue;
                }

                $matched++;
                if ($dryRun) {
                    continue;
                }

                $written = DB::table('ticket_messages')
                    ->where('id', $message->id)
                    ->where('message', $message->message)
                    ->whereNull('webform_metadata')
                    ->update(['webform_metadata' => json_encode($metadata, JSON_THROW_ON_ERROR)]);

                $updated += $written;
                $changed += 1 - $written;
            }

            $this->line(sprintf('Esaminati %d/%d — identificabili: %d — aggiornati: %d', $processed, $total, $matched, $updated));
        });

        $this->table(
            ['Esaminati', 'Identificabili', 'Aggiornati', 'Già popolati', 'Senza corrispondenza', 'Modificati durante la scansione'],
            [[$processed, $matched, $updated, $alreadyPopulated, $processed - $matched - $alreadyPopulated, $changed]],
        );

        return self::SUCCESS;
    }
}
