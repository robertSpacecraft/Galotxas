<?php

namespace App\Services\LeagueCompetition;

use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Exceptions\UnresolvedLeagueRankingException;
use App\Services\Ranking\BuildCategoryLeagueTableService;
use App\Services\Ranking\ResolveMatchBasePointsService;

final class LeagueOfficialRulesV2
{
    public function __construct(private readonly BuildCategoryLeagueTableService $table) {}

    public function rules(string $modality): array
    {
        $target = match ($modality) {
            'singles' => 10,
            'doubles' => 12,
            default => throw new OfficialResultSourceIntegrityException('Modalidad de Liga oficial inválida.'),
        };

        // These are the values of the issued ruleset. Future live rules must
        // select a new version while reconstruction keeps these literals.
        return [
            'version' => 'league-ranking-v1',
            'match_target_score' => $target,
            'points_total' => 3,
            'close_loss_minimum' => 8,
            'winner_points_close' => 2,
            'loser_points_close' => 1,
            'winner_points_otherwise' => 3,
            'loser_points_otherwise' => 0,
            'two_participant_tie' => ['head_to_head'],
            'multi_participant_tie' => ['games_diff', 'games_for'],
            'minimum_eligible' => 2,
        ];
    }

    public function validScore(int $target, ?int $home, ?int $away): bool
    {
        return $home !== null && $away !== null && min($home, $away) >= 0
            && $home !== $away && max($home, $away) === $target;
    }

    public function classify(array $rules, array $eligible, array $fixtures): array
    {
        if (count($eligible) < $rules['minimum_eligible']) {
            throw new OfficialResultSourceIntegrityException('Liga oficial requiere al menos dos elegibles.');
        }
        $entries = collect($eligible)->map(fn (int $id) => (object) ['id' => $id]);
        $results = collect($fixtures)->where('outcome', 'genuine_eligible')
            ->map(fn (array $fixture) => (object) ($fixture + $fixture['state']));
        $table = $this->table->buildVersionOne($entries, $results, fn (int $home, int $away) => ResolveMatchBasePointsService::resolveWithRules(
            $home, $away, $rules['close_loss_minimum'], $rules['winner_points_close'], $rules['loser_points_close'],
            $rules['winner_points_otherwise'], $rules['loser_points_otherwise'],
        ));
        if ($table->unsupportedTieGroups !== []) {
            throw new UnresolvedLeagueRankingException($table->unsupportedTieGroups);
        }

        return $table->rows->all();
    }
}
