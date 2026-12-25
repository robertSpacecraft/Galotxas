<tr>
    <td>{{ $match->scheduled_date?->format('d/m/Y') ?? '—' }}</td>
    <td>{{ $match->scheduled_date?->format('H:i') ?? '—' }}</td>
    <td>{{ $match->venue?->name ?? '—' }}</td>
    @foreach ([$match->homeEntry, $match->awayEntry] as $entry)
        <td>
            {{ $entry?->team?->name ?? $entry?->player?->nickname ?? $entry?->player?->user?->name ?? '—' }}
            @if ($entry?->status === 'withdrawn')
                <span class="badge text-bg-secondary">Retirado</span>
            @endif
        </td>
        @if ($loop->first)
            <td>{{ $match->home_score !== null && $match->away_score !== null ? $match->home_score . ' – ' . $match->away_score : '—' }}</td>
        @endif
    @endforeach
    <td>{{ \App\Services\CupCompetition\CupMatchSportingState::resolutionLabel($match) ?? \App\Services\LeagueCompetition\LeagueMatchWithdrawalState::label($match) ?? $match->status?->value ?? '—' }}</td>
    <td class="text-center">{{ $consultLabel ?? 'Histórico' }}</td>
</tr>
