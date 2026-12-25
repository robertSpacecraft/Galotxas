@php($home = $entries[$match['home_entry_id']]['label'] ?? 'Inscripción '.$match['home_entry_id'])
@php($away = $entries[$match['away_entry_id']]['label'] ?? 'Inscripción '.$match['away_entry_id'])
<li class="mb-2">
    <strong>{{ $home }}</strong> – <strong>{{ $away }}</strong>
    · {{ $rounds[$match['round_id']] ?? 'Jornada' }}
    · {{ $match['scheduled_at'] ? \Carbon\CarbonImmutable::parse($match['scheduled_at'])->timezone('Europe/Madrid')->format('d/m/Y H:i') : 'Sin fecha' }}
    @if ($match['home_score'] !== null && $match['away_score'] !== null)
        · {{ $match['home_score'] }} – {{ $match['away_score'] }}
    @endif
    @isset($note)
        <span class="d-block">{{ $note }}</span>
    @endisset
</li>
