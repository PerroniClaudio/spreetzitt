@php
    $chartImage = @file_get_contents($ticketOutcomesChartUrl);
@endphp
@if ($chartImage !== false)
    <img src="data:image/png;base64,{{ base64_encode($chartImage) }}"
        alt="Eccezioni nelle chiusure, distinte tra Request e Incident"
        style="display: block; width: 100%; height: auto;">
@else
    <span>Grafico delle eccezioni nelle chiusure non disponibile</span>
@endif
<p style="font-size: 10px; text-align: center; margin: 4px 8px 0;">
    Chiusi correttamente (esclusi dal grafico): <strong>{{ $closedCorrectlyOutsideChart }}</strong>
</p>
@if ($chartImage !== false)
    <p style="font-size: 9px; margin: 4px 8px 0;">
        Un ticket può comparire in più voci, per esempio come rifiutato e sostituito.
    </p>
@endif
