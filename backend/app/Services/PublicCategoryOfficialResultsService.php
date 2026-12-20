<?php

namespace App\Services;

use App\Enums\OfficialResultCompetitionPart;
use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Models\Category;
use App\Models\CategoryOfficialResult;
use App\Models\Player;
use App\Services\CupCompetition\CupOfficialSchemaResolver;
use App\Services\CupCompetition\VerifyCupOfficialResult;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use Illuminate\Support\Facades\DB;

class PublicCategoryOfficialResultsService
{
    public function __construct(
        private readonly VerifyLeagueOfficialResult $verifier,
        private readonly CupOfficialSchemaResolver $cupSchemas,
        private readonly VerifyCupOfficialResult $cupVerifier,
        private readonly PublicPlayerIdentityService $identities,
        private readonly PublicIdentityAuthorizationService $authorizations,
    ) {}

    /**
     * @return array{
     *     league: CategoryOfficialResult|null,
     *     cup: CategoryOfficialResult|null
     * }
     */
    public function get(Category $category): array
    {
        return DB::transaction(function () use ($category): array {
            $current = Category::query()->whereKey($category->id)->sharedLock()->firstOrFail();
            abort_unless($current->isEffectivelyPublic(), 404);

            return $this->readCurrent($current);
        });
    }

    private function readCurrent(Category $category): array
    {
        $results = CategoryOfficialResult::query()
            ->select([
                'id',
                'category_id',
                'competition_part',
                'version',
                'status',
                'officialized_at',
            ])
            ->where('category_id', $category->id)
            ->official()
            ->whereIn('competition_part', [
                OfficialResultCompetitionPart::LEAGUE->value,
                OfficialResultCompetitionPart::CUP->value,
            ])
            ->with([
                'leagueRows' => fn ($query) => $query
                    ->select([
                        'id',
                        'official_result_id',
                        'position',
                        'entry_type',
                        'public_display_name',
                        'public_anonymized_at',
                        'played',
                        'wins',
                        'losses',
                        'points',
                        'games_for',
                        'games_against',
                        'games_diff',
                    ])
                    ->orderBy('position'),
                'cupWinner' => fn ($query) => $query
                    ->select([
                        'id',
                        'official_result_id',
                        'entry_type',
                        'public_display_name',
                        'public_anonymized_at',
                    ]),
            ])
            ->get();

        $league = $results->first(
            fn (CategoryOfficialResult $result): bool => $result->competition_part
                === OfficialResultCompetitionPart::LEAGUE,
        );
        $cup = $results->first(
            fn (CategoryOfficialResult $result): bool => $result->competition_part
                === OfficialResultCompetitionPart::CUP,
        );

        if ($league !== null) {
            $this->verifier->verifyStored($league->id);
        }
        if ($cup !== null && $this->cupSchemas->resolve($cup->id) === CupOfficialSchemaResolver::V2) {
            $verified = $this->cupVerifier->verify($cup->id);
            $cup->setAttribute('public_cup_positions', $this->publicCupPositions($verified['participants']));
        }
        $this->assertComplete($league, $cup);

        return [
            'league' => $league,
            'cup' => $cup,
        ];
    }

    private function publicCupPositions(array $participants): array
    {
        $players = Player::query()->whereKey(array_filter(array_column($participants, 'source_player_id')))
            ->with(['user', 'publicIdentityAuthorizations'])->get()->keyBy('id');

        return array_map(function (array $participant) use ($players): array {
            $name = $participant['public_display_name'];
            if ($participant['entry_type'] === 'player') {
                $player = $players->get($participant['source_player_id']);
                if ($player?->birth_date === null
                    || ($this->authorizations->isMinor($player)
                        && $this->identities->resolve($player)->displayName !== $name)) {
                    $name = PublicPlayerIdentityService::NEUTRAL_LABEL;
                }
            }

            return [
                'position' => $participant['final_position'],
                'entry_type' => $participant['entry_type'],
                'public_display_name' => $name,
                'source' => $participant['position_source'],
            ];
        }, $participants);
    }

    private function assertComplete(
        ?CategoryOfficialResult $league,
        ?CategoryOfficialResult $cup,
    ): void {
        if ($league !== null
            && (
                $league->officialized_at === null
                || $league->leagueRows->isEmpty()
                || $league->cupWinner !== null
            )
        ) {
            throw new OfficialResultSourceIntegrityException(
                'El resultado oficial vigente de Liga contiene evidencia tipada incoherente.',
            );
        }

        if ($cup !== null
            && (
                $cup->officialized_at === null
                || ($cup->public_cup_positions === null && $cup->cupWinner === null)
                || $cup->leagueRows->isNotEmpty()
            )
        ) {
            throw new OfficialResultSourceIntegrityException(
                'El resultado oficial vigente de Copa contiene evidencia tipada incoherente.',
            );
        }
    }
}
