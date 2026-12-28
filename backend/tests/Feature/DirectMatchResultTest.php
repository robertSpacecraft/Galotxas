<?php

namespace Tests\Feature;

use App\Enums\OfficialResultCompetitionPart;
use App\Exceptions\ResultRevisionIntegrityException;
use App\Models\MatchResultReport;
use App\Models\Round;
use App\Models\User;
use App\Services\CategoryArchiveService;
use App\Services\CompetitionWithdrawalGuard;
use App\Services\GameMatchResultRevisionWriter;
use App\Services\LeagueCompetition\LeagueProvenance;
use App\Services\MatchParticipantTransaction;
use App\Services\MatchResultReportService;
use App\Services\MatchResultService;
use App\Services\Notifications\MatchResultNotifier;
use App\Services\Ranking\BuildCategoryRankingService;
use App\Services\ResultRevisionCanonicalJson;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\TestWith;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesWithdrawalWriterFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\LegacyResultFlow;
use Tests\TestCase;

/** R1: direct validation, explicit dispute and historical compatibility. */
class DirectMatchResultTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesWithdrawalWriterFixtures;
    use DatabaseTruncation;

    public static function sides(): array
    {
        return ['singles home' => ['singles', 0], 'singles away' => ['singles', 1],
            'doubles home' => ['doubles', 0], 'doubles away' => ['doubles', 1]];
    }

    #[DataProvider('sides')]
    public function test_a_participant_validates_directly_and_the_rival_may_dispute(string $type, int $author): void
    {
        $f = $this->writerFixture($type);
        $target = $type === 'doubles' ? 12 : 10;
        [$user, $rival] = [$f['players'][$author]->user, $f['players'][1 - $author]->user];
        $winner = $author === 0 ? [$target, 3] : [3, $target];

        $response = $this->send($f, $user, 'submit-result', $winner, ['comment' => 'Acta del autor', 'confirmed' => true])
            ->assertOk()
            ->assertJsonPath('message', 'Resultado validado correctamente.')
            ->assertJsonPath('data.match.status', 'validated')
            ->assertJsonPath('data.match.home_score', $winner[0])
            ->assertJsonPath('data.match.away_score', $winner[1])
            ->assertJsonPath('data.match.winner_entry.id', $f['entries'][$author]->id)
            ->assertJsonPath('data.report.status', 'validated')
            ->assertJsonPath('data.report.comment', 'Acta del autor')
            ->assertJsonPath('data.opposite_report', null)
            ->assertJsonMissingPath('data.match.submitted_by')
            ->assertJsonMissingPath('data.match.validated_by')
            ->assertJsonMissingPath('data.report.user_id');
        $this->assertStringNotContainsString($user->email, $response->getContent());

        $match = $f['match']->fresh();
        $this->assertSame([$user->id, $user->id], [$match->submitted_by, $match->validated_by]);
        $revision = DB::table('game_match_result_revisions')->sole();
        $this->assertSame(['report_submitted', 1, $user->id], [$revision->event_kind, (int) $revision->revision_sequence, (int) $revision->actor_source_user_id]);

        // The author is done; the rival has an option, never a pending action.
        $this->workflow($f, $user)->assertJsonPath('data.workflow.can_report', false)->assertJsonPath('data.workflow.can_dispute', false);
        $this->workflow($f, $rival)->assertJsonPath('data.workflow.can_report', false)->assertJsonPath('data.workflow.can_dispute', true)
            ->assertJsonPath('data.workflow.blocked_reason', 'match_closed')
            ->assertJsonPath('data.workflow.opposite_report.status', 'validated')
            ->assertJsonMissingPath('data.workflow.opposite_report.user_id');
        $this->assertNull($this->pendingAction($f, $rival));
        $this->assertNull($this->pendingAction($f, $user));
        $this->assertSame(1, $this->ranking($f)->sum('wins'));

        $this->send($f, $rival, 'dispute-result', array_reverse($winner), ['comment' => 'Versión del rival'])
            ->assertOk()
            ->assertJsonPath('message', 'Se ha detectado una discrepancia. El partido queda en revisión.')
            ->assertJsonPath('data.match.status', 'under_review')
            ->assertJsonPath('data.match.home_score', null)
            ->assertJsonPath('data.match.winner_entry', null)
            ->assertJsonPath('data.report.status', 'conflict')
            ->assertJsonPath('data.opposite_report.status', 'conflict');
        $match->refresh();
        $this->assertSame([null, null], [$match->submitted_by, $match->validated_by]);
        $reports = MatchResultReport::query()->orderBy('id')->get();
        $this->assertSame([[$user->id, ...$winner, 'Acta del autor'], [$rival->id, ...array_reverse($winner), 'Versión del rival']],
            $reports->map(fn ($r) => [$r->user_id, $r->home_score, $r->away_score, $r->comment])->all());
        $this->assertSame(['report_submitted', 'reports_disagreed'], $this->events());
        $this->assertEquals($revision, DB::table('game_match_result_revisions')->orderBy('id')->first(), 'La evidencia anterior no cambia.');
        $this->assertSame(0, $this->ranking($f)->sum('wins'));
        foreach ([$user, $rival] as $participant) {
            $this->workflow($f, $participant)->assertJsonPath('data.workflow.can_dispute', false)
                ->assertJsonPath('data.workflow.blocked_reason', 'under_review');
            $this->assertSame('under_review', $this->pendingAction($f, $participant));
            $this->rejected($f, $participant, 'dispute-result', [$target, 5]);
        }
    }

    #[TestWith([10, 3])]
    #[TestWith([4, 10])]
    #[TestWith([10, 9])]
    public function test_the_administration_resolves_a_dispute_with_either_score_or_a_third_one(int $home, int $away): void
    {
        $f = $this->validated();
        $this->service()->disputeResult($f['match'], $f['players'][1]->user, 4, 10);
        app(MatchResultService::class)->resolveConflict($f['match']->fresh(), $home, $away, $f['admin'],
            writePrecondition: AdministrativeMatchPrecondition::for($f['match']));
        $match = $f['match']->fresh();
        $this->assertSame(['validated', $home, $away, $f['entries'][$home > $away ? 0 : 1]->id, $f['admin']->id],
            [$match->status->value, $match->home_score, $match->away_score, $match->winner_entry_id, $match->validated_by]);
        $this->assertSame(['report_submitted', 'reports_disagreed', 'conflict_resolved'], $this->events());
        $this->assertSame(['conflict', 'conflict'], DB::table('match_result_reports')->pluck('status')->all());
        $this->assertSame(1, $this->ranking($f)->sum('wins'));
        $this->assertVerified($f);
        foreach ([0, 1] as $side) {
            $this->rejected($f, $f['players'][$side]->user, 'dispute-result', [10, 0]);
        }
    }

    public function test_a_first_result_requires_the_explicit_confirmation(): void
    {
        $f = $this->writerFixture();
        $user = $f['players'][0]->user;
        foreach ([[], ['confirmed' => false], ['confirmed' => 'tal vez']] as $flag) {
            $this->send($f, $user, 'submit-result', [10, 3], $flag)->assertUnprocessable()->assertJsonValidationErrors('confirmed');
        }
        $this->assertDatabaseCount('match_result_reports', 0);
        $this->assertSame([], $this->events());
        $this->assertSame('scheduled', $f['match']->fresh()->status->value);
        $this->rejected($f, $user, 'confirm-result', null);
        $this->rejected($f, $f['players'][2]->user, 'submit-result', [10, 3], ['confirmed' => true]);
        $this->rejected($f, $user, 'submit-result', [9, 3], ['confirmed' => true]);
    }

    public function test_a_validated_result_is_never_overwritten_nor_reinterpreted_as_a_dispute(): void
    {
        $f = $this->validated();
        foreach ([0, 1] as $side) {
            foreach ([[10, 3], [3, 10]] as $score) {
                $this->rejected($f, $f['players'][$side]->user, 'submit-result', $score, ['confirmed' => true]);
            }
            $this->rejected($f, $f['players'][$side]->user, 'confirm-result', null);
        }
    }

    public function test_dispute_rejects_own_side_third_parties_equal_and_invalid_scores(): void
    {
        $f = $this->writerFixture('doubles');
        $this->service()->submitReport($f['match'], $f['players'][0]->user, 12, 3, confirmed: true);
        foreach ($f['entries'][0]->team->players as $member) {
            $this->workflow($f, $member->user)->assertJsonPath('data.workflow.can_dispute', false);
            $this->rejected($f, $member->user, 'dispute-result', [3, 12]);
        }
        $this->rejected($f, $f['players'][2]->user, 'dispute-result', [3, 12]);
        $this->rejected($f, $f['admin'], 'dispute-result', [3, 12]);
        foreach ([[12, 3], [12, 12], [10, 3]] as $score) {
            $this->rejected($f, $f['players'][1]->user, 'dispute-result', $score);
        }
        $this->send($f, $f['players'][1]->user, 'dispute-result', [3, 12], ['comment' => str_repeat('a', 2001)])
            ->assertUnprocessable()->assertJsonValidationErrors('comment');
        $this->app['auth']->forgetGuards();
        $this->postJson("/api/v1/matches/{$f['match']->id}/dispute-result", ['home_score' => 3, 'away_score' => 12])->assertUnauthorized();
    }

    public static function ineligibleOrigins(): array
    {
        return array_map(fn ($case) => [$case], ['scheduled', 'historical pending', 'historical agreement', 'administrative',
            'corrected', 'attribution', 'reset', 'reset and validated again', 'report without journal']);
    }

    #[DataProvider('ineligibleOrigins')]
    public function test_only_an_untouched_direct_validation_can_be_disputed(string $case): void
    {
        $f = $this->writerFixture();
        $home = $f['players'][0]->user;
        if (! in_array($case, ['scheduled', 'administrative', 'historical pending', 'historical agreement'], true)) {
            $this->service()->submitReport($f['match'], $home, 10, 3, confirmed: true);
        }
        match ($case) {
            'scheduled' => null,
            'historical pending' => LegacyResultFlow::pending($f['match'], $home, 10, 3),
            'historical agreement' => [LegacyResultFlow::report($f['match'], $home, 10, 3),
                LegacyResultFlow::report($f['match'], $f['players'][1]->user, 10, 3)],
            'administrative' => $this->edit($f, 'validated', 10, 3),
            'corrected' => $this->edit($f, 'validated', 10, 5),
            'attribution' => app(MatchResultService::class)->validateExistingResult($f['match']->fresh(), $f['admin'],
                AdministrativeMatchPrecondition::for($f['match'])),
            'reset' => $this->edit($f, 'scheduled'),
            'reset and validated again' => [$this->edit($f, 'scheduled'), $this->edit($f, 'validated', 10, 3)],
            'report without journal' => DB::table('game_match_result_revisions')->delete(),
        };
        foreach ([0, 1] as $side) {
            $this->workflow($f, $f['players'][$side]->user)->assertJsonPath('data.workflow.can_dispute', false);
            $this->rejected($f, $f['players'][$side]->user, 'dispute-result', [3, 10]);
        }
    }

    public function test_a_calendar_edit_does_not_block_the_dispute(): void
    {
        $f = $this->validated();
        $this->edit($f, 'validated', 10, 3, '2027-07-05 19:00:00');
        $this->assertSame('2027-07-05 19:00:00', $f['match']->fresh()->getRawOriginal('scheduled_date'));
        $this->assertSame(['report_submitted'], $this->events());
        $this->workflow($f, $f['players'][1]->user)->assertJsonPath('data.workflow.can_dispute', true);
        $this->send($f, $f['players'][1]->user, 'dispute-result', [3, 10])->assertOk();
        $this->assertVerified($f);
    }

    public static function protections(): array
    {
        return [['official', 409], ['archived', 422], ['withdrawn', 422], ['final', 422], ['third_place', 422], ['official cup', 409]];
    }

    #[DataProvider('protections')]
    public function test_protected_results_are_neither_offered_nor_disputed(string $case, int $status): void
    {
        $f = $this->writerFixture();
        $cup = in_array($case, ['final', 'third_place', 'official cup'], true);
        if ($cup) {
            // Legacy bracket: there is no accredited draw behind it.
            $f['match']->round->update(['type' => 'cup', 'phase' => 'cup', 'stage' => 'semifinal']);
        }
        $this->service()->submitReport($f['match']->fresh(), $f['players'][0]->user, 10, 3, confirmed: true);
        $this->workflow($f, $f['players'][1]->user)->assertJsonPath('data.workflow.can_dispute', true);
        match ($case) {
            'official' => $this->officialResult($f['category'], OfficialResultCompetitionPart::LEAGUE),
            'official cup' => $this->officialResult($f['category'], OfficialResultCompetitionPart::CUP),
            'archived' => $this->archive($f),
            'withdrawn' => $this->withdraw($this->withdrawalPayload($f, [$f['match']->id])),
            default => Round::factory()->create(['category_id' => $f['category']->id, 'type' => 'cup', 'phase' => 'cup', 'stage' => $case]),
        };
        $this->workflow($f, $f['players'][1]->user)->assertJsonPath('data.workflow.can_dispute', false);
        $this->rejected($f, $f['players'][1]->user, 'dispute-result', [3, 10], status: $status);
    }

    #[TestWith([true, true])]
    #[TestWith([true, false])]
    #[TestWith([false, true])]
    #[TestWith([false, false])]
    public function test_a_historical_pending_report_finishes_through_the_former_flow(bool $journal, bool $agree): void
    {
        $f = $this->writerFixture();
        [$home, $away] = [$f['players'][0]->user, $f['players'][1]->user];
        LegacyResultFlow::pending($f['match'], $home, 10, 3, 'Pendiente antiguo', $journal);
        $this->workflow($f, $away)->assertJsonPath('data.workflow.can_report', true)->assertJsonPath('data.workflow.can_dispute', false)
            ->assertJsonPath('data.workflow.opposite_report.status', 'submitted');
        $this->assertSame('confirm_result', $this->pendingAction($f, $away));
        $this->workflow($f, $home)->assertJsonPath('data.workflow.can_report', false)
            ->assertJsonPath('data.workflow.blocked_reason', 'already_reported_by_you');
        // "Establish" is a different command: a client that did not see the report changes nothing.
        $this->rejected($f, $away, 'submit-result', [3, 10], ['confirmed' => true]);

        ($agree ? $this->send($f, $away, 'confirm-result', null) : $this->send($f, $away, 'submit-result', [3, 10]))
            ->assertOk()->assertJsonPath('data.match.status', $agree ? 'validated' : 'under_review');
        $this->assertSame([...($journal ? ['report_submitted'] : []), $agree ? 'reports_agreed' : 'reports_disagreed'], $this->events());
        $this->assertVerified($f);
    }

    public static function organizationCases(): array
    {
        return [['administrative provisional', 'organization_required', 'organization_required'],
            ['reset pending report', 'already_reported_by_you', 'organization_required'],
            ['reset direct validation', 'already_reported_by_you', 'organization_required'],
            ['reset and submitted again', 'already_reported_by_you', 'organization_required']];
    }

    #[DataProvider('organizationCases')]
    public function test_provisional_results_and_reset_reports_are_left_to_the_organization(string $case, string $author, string $rival): void
    {
        $f = $this->writerFixture();
        $home = $f['players'][0]->user;
        match ($case) {
            'administrative provisional' => $this->edit($f, 'submitted', 10, 3),
            'reset pending report' => [LegacyResultFlow::pending($f['match'], $home, 10, 3), $this->edit($f, 'scheduled')],
            'reset direct validation' => [$this->service()->submitReport($f['match'], $home, 10, 3, confirmed: true), $this->edit($f, 'scheduled')],
            'reset and submitted again' => [LegacyResultFlow::pending($f['match'], $home, 10, 3), $this->edit($f, 'scheduled'), $this->edit($f, 'submitted', 10, 3)],
        };
        foreach ([$author, $rival] as $side => $reason) {
            $user = $f['players'][$side]->user;
            $this->workflow($f, $user)->assertJsonPath('data.workflow.can_report', false)->assertJsonPath('data.workflow.can_dispute', false)
                ->assertJsonPath('data.workflow.blocked_reason', $reason);
            $this->assertNull($this->pendingAction($f, $user));
            $this->rejected($f, $user, 'submit-result', [10, 3], ['confirmed' => true]);
            $this->rejected($f, $user, 'submit-result', [3, 10]);
            $this->rejected($f, $user, 'confirm-result', null);
        }
    }

    public function test_a_failure_after_the_report_leaves_no_partial_validation_or_dispute(): void
    {
        $f = $this->writerFixture();
        $broken = new class(app(LeagueProvenance::class)) extends GameMatchResultRevisionWriter
        {
            public function append(...$arguments): void
            {
                throw new \RuntimeException('Diario no disponible.');
            }
        };
        $service = new MatchResultReportService(app(MatchResultService::class), app(CompetitionWithdrawalGuard::class),
            app(MatchParticipantTransaction::class), $broken, app(MatchResultNotifier::class));
        $before = $this->writerSnapshot();
        $this->assertThrows(fn () => $service->submitReport($f['match'], $f['players'][0]->user, 10, 3, confirmed: true), \RuntimeException::class);
        $this->assertSame($before, $this->writerSnapshot());

        $this->service()->submitReport($f['match'], $f['players'][0]->user, 10, 3, confirmed: true);
        $before = $this->writerSnapshot();
        $this->assertThrows(fn () => $service->disputeResult($f['match'], $f['players'][1]->user, 3, 10), \RuntimeException::class);
        $this->assertSame($before, $this->writerSnapshot());
        $this->assertSame(['report_submitted'], $this->events());
    }

    public static function forgeries(): array
    {
        return array_map(fn ($case) => [$case], ['origin', 'actor', 'validator', 'winner', 'score', 'report score', 'report status', 'inherited actor']);
    }

    /** Rewrites a coherent digest, so only the event semantics can reject it. */
    #[DataProvider('forgeries')]
    public function test_the_journal_accepts_only_the_exact_direct_validation(string $case): void
    {
        $f = $this->validated();
        $row = (array) DB::table('game_match_result_revisions')->sole();
        [$before, $after] = array_map(fn ($key) => json_decode($row[$key], true, 512, JSON_THROW_ON_ERROR), ['before_state_payload', 'after_state_payload']);
        $other = $f['players'][1]->user_id;
        match ($case) {
            'origin' => $before['status'] = 'postponed',
            'actor' => $after['submitted_by'] = $other,
            'validator' => $after['validated_by'] = $other,
            'winner' => $after['winner_entry_id'] = $f['entries'][1]->id,
            'score' => $after['home_score'] = 11,
            'report score' => $after['reports'][0]['away_score'] = 4,
            'report status' => $after['reports'][0]['status'] = 'submitted',
            'inherited actor' => $before['submitted_by'] = $other,
        };
        $causal = json_decode($row['causal_payload'], true, 512, JSON_THROW_ON_ERROR);
        $causal['changed_fields'] = array_keys(array_filter($after, fn ($value, $key) => $before[$key] !== $value, ARRAY_FILTER_USE_BOTH));
        sort($causal['changed_fields'], SORT_STRING);
        $writer = app(GameMatchResultRevisionWriter::class);
        $assert = new \ReflectionMethod($writer, 'assertEvent');
        $actor = $f['players'][0]->user_id;
        $genuine = array_map(fn ($key) => json_decode($row[$key], true), ['before_state_payload', 'after_state_payload', 'causal_payload']);
        $assert->invoke($writer, 'report_submitted', ...[...$genuine, $actor, null]);

        $this->expectException(ResultRevisionIntegrityException::class);
        $assert->invoke($writer, 'report_submitted', $before, $after, $causal, $actor, null);
    }

    public function test_an_altered_journal_never_offers_or_accepts_a_dispute(): void
    {
        $f = $this->validated();
        DB::table('game_match_result_revisions')->update(['revision_digest' => hash('sha256', ResultRevisionCanonicalJson::encode(['otro']))]);
        $this->workflow($f, $f['players'][1]->user)->assertJsonPath('data.workflow.can_dispute', false);
        $this->rejected($f, $f['players'][1]->user, 'dispute-result', [3, 10]);
    }

    private function validated(): array
    {
        $f = $this->writerFixture();
        $this->service()->submitReport($f['match'], $f['players'][0]->user, 10, 3, confirmed: true);

        return $f;
    }

    private function service(): MatchResultReportService
    {
        return app(MatchResultReportService::class);
    }

    private function send(array $f, User $user, string $endpoint, ?array $score, array $extra = []): TestResponse
    {
        // The rate limit has its own test; here every rejection must come from the domain.
        $this->app['cache']->flush();

        return $this->actingAs($user)->postJson("/api/v1/matches/{$f['match']->id}/{$endpoint}",
            [...($score === null ? [] : ['home_score' => $score[0], 'away_score' => $score[1]]), ...$extra]);
    }

    private function rejected(array $f, User $user, string $endpoint, ?array $score, array $extra = [], int $status = 422): void
    {
        $before = [$this->writerSnapshot(), DB::table('game_match_result_revisions')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()];
        $this->send($f, $user, $endpoint, $score, $extra)->assertStatus($status);
        $this->assertSame($before, [$this->writerSnapshot(), DB::table('game_match_result_revisions')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all()]);
    }

    private function workflow(array $f, User $user): TestResponse
    {
        return $this->actingAs($user)->getJson("/api/v1/matches/{$f['match']->id}/workflow")->assertOk();
    }

    private function pendingAction(array $f, User $user): ?string
    {
        return collect($this->actingAs($user)->getJson('/api/v1/me/matches/pending-actions')->assertOk()->json('data'))
            ->firstWhere('match.id', $f['match']->id)['type'] ?? null;
    }

    private function edit(array $f, string $status, ?int $home = null, ?int $away = null, string $date = '2027-07-02 17:00:00'): void
    {
        app(MatchResultService::class)->updateFromAdmin($f['match']->fresh(), $f['category']->id, CarbonImmutable::parse($date),
            $f['venue']->id, $status, $home, $away, $f['admin'], AdministrativeMatchPrecondition::for($f['match']));
    }

    private function archive(array $f): void
    {
        $service = app(CategoryArchiveService::class);
        $preview = $service->preview($f['category']->fresh(), 'archived', $f['admin']);
        $service->confirm($f['category']->fresh(), 'archived', $f['admin'], 'Archivo de prueba', $preview['digest']);
    }

    private function ranking(array $f)
    {
        return app(BuildCategoryRankingService::class)->build($f['category']->fresh());
    }

    private function events(): array
    {
        return DB::table('game_match_result_revisions')->orderBy('revision_sequence')->pluck('event_kind')->all();
    }

    private function assertVerified(array $f): void
    {
        DB::transaction(fn () => app(GameMatchResultRevisionWriter::class)->before($f['match']->fresh(['round'])));
        $this->addToAssertionCount(1);
    }
}
