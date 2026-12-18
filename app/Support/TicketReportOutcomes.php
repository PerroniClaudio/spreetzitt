<?php

namespace App\Support;

use App\Models\Ticket;
use Carbon\CarbonImmutable;

class TicketReportOutcomes
{
    public static function forPeriod(array $tickets, ?string $from, string $to): array
    {
        $start = $from ? CarbonImmutable::parse($from)->startOfDay() : null;
        $end = CarbonImmutable::parse($to)->endOfDay();
        $closed = collect($tickets)->filter(function (array $ticket) use ($start, $end) {
            $value = $ticket['closing_message']['date'] ?? null;
            if (! $value) {
                return false;
            }

            $closedAt = CarbonImmutable::parse($value);

            return $closedAt->lte($end) && (! $start || $closedAt->gte($start));
        });

        $replacedIds = Ticket::whereIn('id', $closed->pluck('data.id'))
            ->whereHas('replacementTickets', fn ($query) => $query->where('created_at', '<=', $end))
            ->pluck('id')->flip();

        $emptyCounts = ['rejected' => 0, 'replaced' => 0, 'incorrect_form' => 0];
        $totals = ['request' => $emptyCounts, 'incident' => $emptyCounts, 'closed_correctly' => 0];

        foreach ($closed as $row) {
            $ticket = $row['data'];
            $category = data_get($ticket, 'ticketType.category.is_problem') ? 'incident' : 'request';
            $rejected = (bool) ($ticket['is_rejected'] ?? false);
            $replaced = $replacedIds->has($ticket['id']);
            $incorrectForm = isset($ticket['is_form_correct']) && ! $ticket['is_form_correct'];
            $totals[$category]['rejected'] += (int) $rejected;
            $totals[$category]['replaced'] += (int) $replaced;
            $totals[$category]['incorrect_form'] += (int) $incorrectForm;
            $totals['closed_correctly'] += (int) (! $rejected && ! $replaced && ! $incorrectForm);
        }

        return $totals;
    }

    public static function chartUrl(array $totals, string $requestColor, string $incidentColor): string
    {
        $datasets = [];
        foreach (['request' => ['Request', $requestColor], 'incident' => ['Incident', $incidentColor]] as $category => [$label, $color]) {
            $values = array_values($totals[$category]);
            $datasets[] = [
                'label' => $label,
                'data' => $values,
                'backgroundColor' => $color,
                'datalabels' => ['display' => array_map(fn (int $value) => $value > 0, $values)],
            ];
        }

        return 'https://quickchart.io/chart?'.http_build_query([
            'width' => 720,
            'height' => 220,
            'c' => json_encode([
                'type' => 'horizontalBar',
                'data' => [
                    'labels' => ['Rifiutati', 'Sostituiti', 'Form non corretto'],
                    'datasets' => $datasets,
                ],
                'options' => [
                    'title' => ['display' => true, 'text' => 'Eccezioni nelle chiusure', 'fontSize' => 16],
                    'legend' => ['display' => true, 'position' => 'bottom'],
                    'scales' => [
                        'xAxes' => [['stacked' => true, 'ticks' => ['beginAtZero' => true, 'min' => 0, 'suggestedMax' => 1, 'precision' => 0]]],
                        'yAxes' => [['stacked' => true]],
                    ],
                    'plugins' => [
                        'datalabels' => [
                            'color' => '#1f2937',
                            'anchor' => 'center',
                            'align' => 'center',
                            'font' => ['weight' => 'bold'],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR),
        ]);
    }
}
