<?php

namespace App\Services\CupCompetition;

use App\Exceptions\OfficialResultSourceIntegrityException;
use App\Exceptions\ResultRevisionIntegrityException;
use App\Services\CupCompetition\CupOfficialSourceV2 as Source;
use App\Services\GameMatchResultRevisionWriter as Journal;
use App\Services\LeagueCompetition\LeagueOfficialProjectionsV2;
use App\Services\LeagueCompetition\LeagueOfficialSourceV2;
use App\Services\LeagueCompetition\VerifyLeagueOfficialResult;
use Illuminate\Support\Facades\DB;

/** Reconstructs from issued bytes and the immutable B4.1/B4.2 and revision records. */
final class VerifyCupOfficialSourceV2
{
    public function __construct(
        private readonly Source $source,
        private readonly VerifyLeagueOfficialResult $league,
        private readonly Journal $journal,
        private readonly CupSportingProgress $sport,
    ) {}

    public function verify(string $bytes, string $digest): array
    {
        Source::assert(hash_equals(hash('sha256', $bytes), $digest), 'digest');
        $payload = $this->source->decode($bytes);
        $draw = $this->verifyDraw($payload);
        $this->verifyRenunciations($payload, $draw);

        $participants = array_intersect_key(array_column($draw['participants'], null, 'id'),
            array_flip(array_column($draw['selection'], 'entry_id')));
        $fixtures = $this->verifyFixtures($payload, $draw, $participants);
        $semis = array_slice(array_values($fixtures), 0, 2);
        $later = array_column(array_slice(array_values($fixtures), 2), null, 'stage');
        $withdrawals = $this->withdrawals($payload);
        $resolutions = $this->resolutions($payload, array_keys($fixtures), array_keys($withdrawals));
        $this->sport->assertWithdrawalScopes($payload['draw']['id'], $fixtures, $participants, $withdrawals);
        $progress = $this->sport->evaluate($payload['category']['modality'], $semis, $later, $withdrawals);
        $this->sport->assertResolutions($progress, $withdrawals, $resolutions);
        Source::assert($progress['classification_complete'], 'clasificación completa');
        Source::assertEqual(Source::positions($progress), $payload['positions'], 'trayectorias y posiciones');
        $this->verifyIdentities($payload, $participants);

        return ['payload' => $payload, 'draw' => $draw, 'participants' => $participants,
            'progress' => $progress, 'match_snapshots' => $this->playedSnapshots($payload)];
    }

    private function verifyDraw(array $payload): array
    {
        $ref = $payload['draw'];
        $row = DB::table('cup_draw_sources')->where('id', $ref['id'])->first();
        Source::assert($row !== null && $row->source_schema === CupDrawSourceV1::SCHEMA
            && $row->payload_digest === $ref['digest'] && $row->draw_sequence === $ref['sequence']
            && hash_equals($ref['digest'], hash('sha256', $row->canonical_payload)), 'identidad y digest del cuadro');
        $draw = CupDrawSourceV1::decode($row->canonical_payload);
        Source::assert($draw['draw_sequence'] === $row->draw_sequence && $draw['category']['id'] === $row->category_id
            && $draw['semifinal']['round_id'] === $row->semifinal_round_id
            && $draw['league']['official_result_id'] === $row->league_official_result_id, 'columnas del cuadro');
        foreach (['category', 'league', 'selection'] as $field) {
            Source::assertEqual($draw[$field], $payload[$field], $field.' del cuadro');
        }

        $league = $this->league->verify($draw['league']['official_result_id'], LeagueOfficialSourceV2::SCHEMA);
        [$classification, $participants] = CupQualificationReader::eligibleFromVerifiedLeague($league['payload']);
        Source::assertEqual($draw['league'], CupQualificationReader::leagueReference($league['root']), 'versión de Liga');
        Source::assertEqual($draw['category'], $league['payload']['category'], 'categoría en Liga');
        Source::assertEqual($draw['classification'], $classification, 'derechos de clasificación');
        Source::assertEqual($draw['participants'], $participants, 'participantes en Liga');

        return $draw;
    }

    /** Read only the renunciations frozen by the draw. Later draws can have additional ones. */
    public function renunciationsForDraw(array $draw): array
    {
        return DB::table('cup_renunciations')->whereIntegerInRaw('id', array_column($draw['renunciations'], 'id'))
            ->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
    }

    private function verifyRenunciations(array $payload, array $draw): void
    {
        $rows = $this->renunciationsForDraw($draw);
        Source::assertEqual(Source::references($rows), $payload['renunciations'], 'referencias de renuncias');
        $seen = [];
        $verified = [];
        foreach ($rows as $row) {
            $id = $row['league_official_result_id'];
            $league = $seen[$id] ??= $this->league->verify($id, LeagueOfficialSourceV2::SCHEMA);
            [$classification, $participants] = CupQualificationReader::eligibleFromVerifiedLeague($league['payload']);
            $entry = array_column($participants, null, 'id')[$row['category_entry_id']] ?? null;
            Source::assert($row['category_id'] === $draw['category']['id'] && $league['root']['category_id'] === $row['category_id']
                && $league['root']['source_digest'] === $row['league_source_digest'] && $entry !== null
                && (array_column($classification, 'position', 'entry_id')[$entry['id']] ?? null) === $row['league_position']
                && ($row['affected_player_id'] === null || in_array($row['affected_player_id'], CupSportingProgress::players($entry), true)),
                'derecho y miembro en la renuncia');
            $verified[] = ['id' => $row['id'], 'entry_id' => $row['category_entry_id'],
                'affected_player_id' => $row['affected_player_id'], 'league_official_result_id' => $id,
                'league_position' => $row['league_position']];
        }
        Source::assertEqual($draw['renunciations'], $verified, 'renuncias del cuadro');
    }

    private function verifyFixtures(array $payload, array $draw, array $participants): array
    {
        Source::assert(array_column($payload['fixtures'], 'stage') === ['semifinal', 'semifinal', 'final', 'third_place'], 'orden de fases');
        $fixtures = [];
        $roundIds = [];
        foreach ($payload['fixtures'] as $index => $fixture) {
            $state = $fixture['state'];
            $id = $state['game_match_id'];
            $roundIds[] = $state['round_id'];
            $entryIds = [$state['home_entry_id'], $state['away_entry_id']];
            Source::assert(! isset($fixtures[$id]) && isset($participants[$entryIds[0]], $participants[$entryIds[1]])
                && $entryIds[0] !== $entryIds[1], 'pertenencia de los cruces');
            if ($index < 2) {
                $expected = $draw['semifinal']['fixtures'][$index];
                Source::assert($id === $expected['id'] && $state['round_id'] === $draw['semifinal']['round_id']
                    && $entryIds === [$expected['home_entry_id'], $expected['away_entry_id']], 'emparejamiento original');
            }
            $this->verifyJournal($payload['category'], $state, $fixture['revisions'], $participants);
            $fixtures[$id] = ['id' => $id, 'entry_ids' => $entryIds, 'stage' => $fixture['stage']] + $state;
        }
        Source::assert(count(array_unique($roundIds)) === 3, 'rondas diferenciadas');

        return $fixtures;
    }

    private function verifyJournal(array $category, array $state, array $references, array $participants): void
    {
        try {
            $this->journal->verifyCupV2Prefix($category['id'], $state, $references);
        } catch (ResultRevisionIntegrityException) {
            throw new OfficialResultSourceIntegrityException('Revisiones históricas de Copa incoherentes.');
        }

        $lastId = 0;
        $sides = [];
        foreach ($state['reports'] as $report) {
            $entry = $state[$report['side'].'_entry_id'];
            Source::assert($lastId < $report['id'] && ! isset($sides[$report['side']])
                && in_array($report['player_id'], CupSportingProgress::players($participants[$entry]), true), 'reporte y lado acreditados');
            $lastId = $report['id'];
            $sides[$report['side']] = true;
        }
        if ($state['status'] === 'validated') {
            Source::assert($state['validated_by'] !== null && $references !== [], 'validación genuina');
        }
    }

    private function withdrawals(array $payload): array
    {
        $rows = DB::table('cup_withdrawals')->where('cup_draw_source_id', $payload['draw']['id'])->orderBy('id')
            ->get()->keyBy('id')->map(fn ($row): array => (array) $row)->all();
        Source::assertEqual(Source::references($rows), $payload['withdrawals'], 'retiradas del cuadro');

        return $rows;
    }

    private function resolutions(array $payload, array $matchIds, array $withdrawalIds): array
    {
        $rows = DB::table('cup_withdrawal_resolutions')->whereIntegerInRaw('game_match_id', $matchIds)
            ->orWhereIntegerInRaw('first_withdrawal_id', $withdrawalIds)->orWhereIntegerInRaw('second_withdrawal_id', $withdrawalIds)
            ->orderBy('id')->get()->map(fn ($row): array => (array) $row)->all();
        Source::assertEqual(Source::references($rows), $payload['resolutions'], 'resoluciones del cuadro');

        return $rows;
    }

    private function verifyIdentities(array $payload, array $participants): void
    {
        $ids = array_keys($participants);
        sort($ids, SORT_NUMERIC);
        Source::assert(array_column($payload['identities'], 'entry_id') === $ids, 'cuatro identidades en orden de inscripción');
        foreach ($payload['identities'] as $identity) {
            $id = $identity['entry_id'];
            LeagueOfficialProjectionsV2::identity($identity + ['source_entry_id' => $id,
                'entry_type' => $participants[$id]['entry_type'], 'public_anonymized_at' => null]);
        }
    }

    private function playedSnapshots(array $payload): array
    {
        $snapshots = [];
        foreach ($payload['fixtures'] as $fixture) {
            $state = $fixture['state'];
            if ($state['status'] === 'validated') {
                $snapshots[] = ['source_game_match_id' => $state['game_match_id'], 'source_round_id' => $state['round_id'],
                    'stage' => $fixture['stage']] + array_intersect_key($state, array_flip(['home_entry_id', 'away_entry_id',
                        'home_score', 'away_score', 'winner_entry_id']));
            }
        }

        return $snapshots;
    }
}
