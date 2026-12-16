<?php

namespace Tests\Feature;

use App\Exceptions\ScheduleMutationConflictException;
use App\Models\Championship;
use App\Services\GenerateCupService;
use App\Services\GenerateLeagueScheduleService;
use App\Services\MatchResultService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\CreatesLeagueProvenanceFixtures;
use Tests\Support\AdministrativeMatchPrecondition;
use Tests\Support\AncestorRaceTestCase;

class AncestorGeneratorBoundaryConcurrencyTest extends AncestorRaceTestCase
{
    use CreatesLeagueProvenanceFixtures;

    public static function boundaries(): array
    {
        $cases = [];
        foreach (['league', 'cup-regenerate-preparatory', 'cup-delete'] as $operation) {
            foreach (['revision', 'manifest'] as $evidence) {
                foreach (['championship', 'season'] as $kind) {
                    foreach ([true, false] as $writerFirst) {
                        foreach (['api', 'blade'] as $http) {
                            $cases[$operation.'-'.$evidence.'-'.$kind.'-'.($writerFirst ? 'writer' : 'delete').'-'.$http] = [$operation, $evidence, $kind, $writerFirst, $http];
                        }
                    }
                }
            }
        }

        return $cases;
    }

    #[DataProvider('boundaries')]
    public function test_regeneration_and_direct_cup_boundary_preserve_revisions_or_permanent_manifest(string $operation, string $evidence, string $kind, bool $writerFirst, string $http): void
    {
        $f = $this->writerFixture();
        $h = $this->hierarchy($kind, $f['category'], false);
        $category = $f['category'];
        if ($operation === 'league') {
            app(GenerateLeagueScheduleService::class)->generate($category->championship);
            $match = $category->rounds()->where('type', 'league')->firstOrFail()->matches()->firstOrFail();
        } else {
            app(GenerateCupService::class)->generateSemifinals($category);
            $match = $category->rounds()->where('type', 'cup')->firstOrFail()->matches()->firstOrFail();
        }
        if ($evidence === 'revision') {
            $service = app(MatchResultService::class);
            $service->updateFromAdmin($match, $category->id, CarbonImmutable::parse($match->scheduled_date), $match->venue_id,
                'validated', 10, 0, $f['admin'], AdministrativeMatchPrecondition::for($match));
            $service->updateFromAdmin($match->fresh(), $category->id, CarbonImmutable::parse($match->scheduled_date), $match->venue_id,
                'scheduled', null, null, $f['admin'], AdministrativeMatchPrecondition::for($match));
        } elseif ($operation === 'league') {
            // The permanent evidence still blocks deletion when its manifest
            // can no longer be verified for generation.
            DB::table('league_generation_manifests')->where('category_id', $category->id)
                ->update(['manifest_digest' => str_repeat('c', 64)]);
        } else {
            $this->manifest($this->genesis($category));
        }
        $this->cover($h['root']);
        $writer = ['operation' => $operation, 'category' => $category->id];
        $delete = ['operation' => 'delete', 'kind' => $kind, 'root' => $h['root']->id, 'admin' => $f['admin']->id, 'http' => $http];
        [$first, $second, $before, $after] = $this->race($writerFirst ? $writer : $delete,
            $writerFirst ? $delete : $writer, 'categories', 'championships', $h['championship']->id);
        [$generation, $deletion] = $writerFirst ? [$first, $second] : [$second, $first];
        $this->assertDelete($deletion, false, $http);
        $this->assertSame($before['league_generation_manifests'], $after['league_generation_manifests']);
        $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
        if ($evidence === 'revision' || $operation === 'league') {
            // Liga protects revisions and rejects an unverifiable manifest.
            $this->assertSame('exception', $generation['status']);
            $this->assertSame(ScheduleMutationConflictException::class, $generation['class'], json_encode($generation['chain']));
            $this->assertSame(match (true) {
                $evidence !== 'revision' => ScheduleMutationConflictException::LEAGUE_PROVENANCE,
                $operation === 'cup-delete' => ScheduleMutationConflictException::PROTECTED_CUP,
                default => ScheduleMutationConflictException::PROTECTED_CALENDAR,
            }, $generation['chain'][0]['message']);
            $this->assertNull($generation['errno']);
            $this->assertSame([], array_filter($generation['sql'], fn ($statement) => preg_match('/^(delete|insert) /i', $statement['sql'])));
            $this->assertSame(0, $generation['commits']);
            $this->assertSame(1, $generation['rollbacks']);
            $this->assertSame($before, $after, 'The complete old calendar and history survive rejection');
        } else {
            $this->assertSame('ok', $generation['status'], json_encode($generation['chain'] ?? []));
            $this->assertSame(1, $generation['commits']);
            $this->assertSame(end($generation['snapshots']), $after);
        }
        $this->evidence['classification'] = ['proof_type' => $evidence === 'revision' ? 'real Stage 2 revisions / E6 preflight rejection'
            : ($operation === 'league' ? 'instrumented manifest with discordant digest / provenance rejection' : 'real generator / synthetic permanent manifest fixture race'),
            'operation' => $operation, 'evidence' => $evidence, 'kind' => $kind, 'writer_first' => $writerFirst, 'http' => $http];
    }

    public static function losingRoutes(): array
    {
        return [['championship', 'league'], ['season', 'league'], ['championship', 'cup'], ['season', 'cup']];
    }

    #[DataProvider('losingRoutes')]
    public function test_real_blade_generator_after_ancestor_disappearance_has_no_partial_rows_or_false_success(string $kind, string $operation): void
    {
        $f = $this->writerFixture();
        $h = $this->hierarchy($kind, $f['category'], false);
        $writer = ['operation' => 'writer-http', 'admin' => $f['admin']->id,
            'route' => $operation === 'league' ? '/admin/championships/'.$h['championship']->id.'/generate-league'
                : '/admin/categories/'.$f['category']->id.'/generate-cup'];
        $delete = ['operation' => 'delete', 'kind' => $kind, 'root' => $h['root']->id, 'admin' => $f['admin']->id, 'http' => 'api'];
        [$deletion, $generation, $before, $after] = $this->race(
            $delete, $writer, 'categories', 'championships', $h['championship']->id,
        );
        $this->assertDelete($deletion, true, 'api');
        $this->assertSame(404, $generation['http']);
        $this->assertSame(Championship::class, $generation['http_failure']['missing_model']);
        $this->assertSame([$h['championship']->id], $generation['http_failure']['missing_ids']);
        $this->assertArrayNotHasKey('success', $generation['flash']);
        $this->assertArrayNotHasKey('error', $generation['flash']);
        $this->assertSame(0, $generation['commits']);
        $this->assertSame(1, $generation['rollbacks']);
        $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
        $this->assertNotContains($f['category']->id, array_column($after['categories'], 'id'));
        $this->evidence['classification'] = ['proof_type' => 'real Blade '.($operation === 'league' ? 'Liga' : 'Cup').' loses ancestor / certified root absence',
            'kind' => $kind, 'operation' => $operation];
    }
}
