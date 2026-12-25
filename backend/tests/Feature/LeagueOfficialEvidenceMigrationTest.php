<?php

namespace Tests\Feature;

use App\Models\CategoryOfficialResult;
use App\Support\Migrations\ExecutionJournal;
use App\Support\Migrations\ExecutionJournalException;
use App\Support\Migrations\LeagueOfficialEvidenceMigration;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

class LeagueOfficialEvidenceMigrationTest extends TestCase
{
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    public function test_create_only_migration_installs_empty_owned_tables(): void
    {
        foreach (['category_official_result_sources', 'category_official_result_participants'] as $table) {
            $this->assertDatabaseCount($table, 0);
            $sql = (array) DB::selectOne("SHOW CREATE TABLE `{$table}`");
            $effective = file_get_contents(database_path("schema/league-official-v2/{$table}.effective.sql"));
            $actual = preg_replace('/galotxas:g03-b2c5:[0-9a-f]{32}/', 'galotxas:g03-b2c5:TOKEN', $sql['Create Table']);
            $this->assertSame(rtrim($effective, "\n"), $actual);
        }
        $this->assertSame(4, DB::table('information_schema.TRIGGERS')->whereRaw('TRIGGER_SCHEMA = DATABASE()')
            ->whereIn('EVENT_OBJECT_TABLE', ['category_official_result_sources', 'category_official_result_participants'])->count());
        $migration = require database_path('migrations/2026_12_18_000000_create_league_official_evidence.php');
        $this->expectException(\LogicException::class);
        $migration->down();
    }

    public function test_checks_enforce_local_source_identity_and_the_only_participant_combinations(): void
    {
        $root = CategoryOfficialResult::factory()->create();
        $source = [
            'official_result_id' => $root->id, 'source_schema' => 'league-source-v2', 'canonical_payload' => '{"schema":"league-source-v2"}',
            'payload_digest' => hash('sha256', '{"schema":"league-source-v2"}'), 'recorded_at' => now(),
        ];
        foreach ([['source_schema' => 'league-source-v1'], ['payload_digest' => str_repeat('0', 64)],
            ['canonical_payload' => '[]', 'payload_digest' => hash('sha256', '[]')]] as $bad) {
            $this->assertRejected('category_official_result_sources', array_replace($source, $bad), 4025);
        }
        DB::table('category_official_result_sources')->insert($source);
        $this->assertRejected('category_official_result_sources', $source, 1062);
        $entry = [
            'official_result_id' => $root->id, 'source_entry_id' => 1, 'entry_type' => 'player',
            'source_player_id' => 8, 'source_team_id' => null, 'members_payload' => '[]', 'eligible' => 1, 'cohort_member' => 1,
            'withdrawal_id' => null, 'observation_id' => null, 'withdrawal_context' => null,
            'display_name_snapshot' => 'Lucía', 'identity_projection' => 'anonymous', 'public_display_name' => 'Participante',
            'public_anonymized_at' => null, 'recorded_at' => now(),
        ];
        $table = 'category_official_result_participants';
        foreach ([
            ['source_entry_id' => 0], ['source_player_id' => 0], ['source_team_id' => 9], ['cohort_member' => 0],
            ['eligible' => 0], ['withdrawal_id' => 1], ['members_payload' => '{}'], ['public_anonymized_at' => now()],
            ['eligible' => 0, 'withdrawal_id' => 1, 'observation_id' => 2, 'withdrawal_context' => 'before_first_generation'],
        ] as $bad) {
            $this->assertRejected($table, array_replace($entry, $bad), 4025);
        }
        DB::table($table)->insert($entry);
        $this->assertRejected($table, $entry, 1062);
        $team = array_replace($entry, [
            'source_entry_id' => 2, 'entry_type' => 'team', 'source_player_id' => null, 'source_team_id' => 10,
            'identity_projection' => 'team_name', 'public_display_name' => 'Pareja',
            'eligible' => 0, 'withdrawal_id' => 1, 'observation_id' => 2, 'withdrawal_context' => 'manifested_generation',
        ]);
        foreach (['[]', '[{},{}]', '[{"player_id":1,"role":"front"},{"player_id":2,"role":"front"}]',
            '[{"player_id":0,"role":"front"},{"player_id":2,"role":"back"}]',
            '[{"player_id":1,"role":"front"},{"player_id":1,"role":"back"}]'] as $badMembers) {
            $this->assertRejected($table, array_replace($team, ['members_payload' => $badMembers]), 4025);
        }
        DB::table($table)->insert(array_replace($team, ['members_payload' => '[{"player_id":1,"role":"front"},{"player_id":2,"role":"back"}]']));
        DB::table($table)->insert(array_replace($entry, ['source_entry_id' => 3, 'eligible' => 0, 'cohort_member' => 0,
            'withdrawal_id' => 4, 'observation_id' => 5, 'withdrawal_context' => 'before_first_generation']));
        $this->assertDatabaseCount($table, 3);
    }

    public function test_create_only_migration_preserves_existing_official_rows_without_backfill(): void
    {
        $root = CategoryOfficialResult::factory()->create();
        $old = DB::table('category_official_results')->where('id', $root->id)->sole();

        DB::statement('DROP TABLE category_official_result_participants, category_official_result_sources');
        (new LeagueOfficialEvidenceMigration)->up();

        $this->assertEquals($old, DB::table('category_official_results')->where('id', $root->id)->sole());
        $this->assertDatabaseCount('category_official_result_sources', 0);
        $this->assertDatabaseCount('category_official_result_participants', 0);
    }

    public function test_collision_rejects_replay_and_lost_ack_keeps_unresolved_intent(): void
    {
        $directory = sys_get_temp_dir().'/league-official-ddl-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        try {
            (new LeagueOfficialEvidenceMigration(new ExecutionJournal($directory)))->up();
            $this->fail('Se permitió repetir una migración con sus objetos presentes.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Colisión DDL', $error->getMessage());
        }
        $this->assertSame([], glob($directory.'/*.jsonl'));
        DB::statement('DROP TABLE category_official_result_participants, category_official_result_sources');
        try {
            $failed = new class(new ExecutionJournal($directory)) extends LeagueOfficialEvidenceMigration
            {
                protected function executeCreate(PDO $pdo, string $sql): void
                {
                    parent::executeCreate($pdo, $sql);
                    throw new RuntimeException('ACK de CREATE perdido por inyección controlada');
                }
            };
            try {
                $failed->up();
                $this->fail('La ejecución incierta llegó a confirmar.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('ACK de CREATE', $error->getMessage());
            }
            [$journal] = glob($directory.'/*.jsonl');
            $states = array_map(fn ($line) => json_decode($line, true, flags: JSON_THROW_ON_ERROR)['state'], file($journal));
            $this->assertSame(['prepared', 'ddl_in_flight'], $states);
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('category_official_result_sources'));
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('category_official_result_participants'));
            try {
                (new LeagueOfficialEvidenceMigration(new ExecutionJournal($directory)))->up();
                $this->fail('Se permitió el replay tras un ACK perdido.');
            } catch (ExecutionJournalException $error) {
                $this->assertStringContainsString('sin resolver', $error->getMessage());
            }
            $this->assertSame([$journal], glob($directory.'/*.jsonl'));
        } finally {
            // Isolated fixture recovery only. Production recovery requires an operator.
            DB::statement('DROP TABLE IF EXISTS category_official_result_participants, category_official_result_sources');
            (new LeagueOfficialEvidenceMigration)->up();
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    private function assertRejected(string $table, array $row, int $errno): void
    {
        try {
            DB::table($table)->insert($row);
            $this->fail('El esquema aceptó una combinación no autorizada.');
        } catch (QueryException $error) {
            $this->assertSame($errno, (int) $error->errorInfo[1]);
        }
    }
}
