<?php

namespace Tests\Feature;

use App\Models\CategoryOfficialResult;
use App\Support\Migrations\CupOfficialEvidenceMigration;
use App\Support\Migrations\ExecutionJournal;
use App\Support\Migrations\ExecutionJournalException;
use Illuminate\Database\QueryException;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Support\Facades\DB;
use PDO;
use RuntimeException;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\Concerns\CreatesAccreditedCupFixture;
use Tests\Concerns\CreatesOfficialLeagueFixture;
use Tests\TestCase;

class CupOfficialEvidenceMigrationTest extends TestCase
{
    use CleansTruncatedDatabase;
    use CreatesAccreditedCupFixture;
    use CreatesOfficialLeagueFixture;
    use DatabaseTruncation;

    public function test_create_only_migration_installs_the_literal_effective_ddl_and_triggers(): void
    {
        foreach (CupOfficialEvidenceMigration::TABLES as $table) {
            $this->assertDatabaseCount($table, 0);
            $create = (array) DB::selectOne("SHOW CREATE TABLE `{$table}`");
            $actual = preg_replace('/galotxas:g03-b4-3:[0-9a-f]{32}/', 'galotxas:g03-b4-3:TOKEN', $create['Create Table']);
            $this->assertSame(rtrim(file_get_contents(database_path("schema/cup-official-v2/{$table}.effective.sql")), "\n"), $actual);
        }
        $this->assertSame(['cup_official_participants_no_delete', 'cup_official_participants_no_update',
            'cup_official_sources_no_delete', 'cup_official_sources_no_update'],
            DB::table('information_schema.TRIGGERS')->whereRaw('TRIGGER_SCHEMA = DATABASE()')
                ->whereIn('EVENT_OBJECT_TABLE', CupOfficialEvidenceMigration::TABLES)->orderBy('TRIGGER_NAME')->pluck('TRIGGER_NAME')->all());
        $this->assertSame(1, DB::table('migrations')->where('migration', CupOfficialEvidenceMigration::NAME)->count());
        $migration = require database_path('migrations/'.CupOfficialEvidenceMigration::NAME.'.php');
        $this->expectException(\LogicException::class);
        $migration->down();
    }

    public function test_checks_unique_keys_restrictive_keys_and_immutability(): void
    {
        [$category, $admin] = $this->accreditedCup();
        $draw = DB::table('cup_draw_sources')->sole();
        $root = CategoryOfficialResult::factory()->create(['category_id' => $category->id, 'competition_part' => 'cup']);
        $payload = '{"schema":"cup-source-v2"}';
        $coordinates = '{"schema":"cup-official-coordinates-v1"}';
        $source = [
            'official_result_id' => $root->id, 'category_id' => $category->id, 'official_version' => 1,
            'cup_draw_source_id' => $draw->id, 'source_schema' => 'cup-source-v2', 'canonical_payload' => $payload,
            'payload_digest' => hash('sha256', $payload), 'coordinates_schema' => 'cup-official-coordinates-v1',
            'coordinates_payload' => $coordinates, 'coordinates_digest' => hash('sha256', $coordinates),
            'actor_user_id' => $admin->id, 'actor_name_snapshot' => 'Administración', 'recorded_at' => now(),
        ];
        foreach ([['source_schema' => 'cup-source-v1'], ['payload_digest' => str_repeat('0', 64)],
            ['coordinates_schema' => 'cup-official-coordinates-v0'], ['coordinates_digest' => str_repeat('0', 64)],
            ['canonical_payload' => '[]', 'payload_digest' => hash('sha256', '[]')], ['official_version' => 0]] as $bad) {
            $this->assertRejected('cup_official_sources', array_replace($source, $bad), 4025);
        }
        foreach ([['cup_draw_sources' => 'cup_draw_source_id'], ['categories' => 'category_id'],
            ['category_official_results' => 'official_result_id']] as $foreign) {
            $this->assertRejected('cup_official_sources', array_replace($source, [current($foreign) => 999999]), 1452);
        }
        DB::table('cup_official_sources')->insert($source);
        $this->assertRejected('cup_official_sources', $source, 1062);
        $other = CategoryOfficialResult::factory()->reopened()->create(['category_id' => $category->id, 'competition_part' => 'cup', 'version' => 2]);
        // UNIQUE(category_id, official_version): an ordinal is issued once per category.
        $this->assertRejected('cup_official_sources', array_replace($source, ['official_result_id' => $other->id]), 1062);

        $entry = [
            'official_result_id' => $root->id, 'final_position' => 1, 'source_entry_id' => 1, 'entry_type' => 'player',
            'source_player_id' => 8, 'source_team_id' => null, 'members_payload' => '[]', 'seed' => 1, 'league_position' => 1,
            'decisive_match_id' => 3, 'position_source' => 'played', 'display_name_snapshot' => 'Lucía',
            'identity_projection' => 'anonymous', 'public_display_name' => 'Participante', 'public_anonymized_at' => null,
            'recorded_at' => now(),
        ];
        $table = 'cup_official_participants';
        foreach ([['final_position' => 0], ['final_position' => 5], ['seed' => 5], ['source_entry_id' => 0],
            ['source_team_id' => 9], ['source_player_id' => null], ['members_payload' => '{}'], ['position_source' => 'forfeit'],
            ['public_anonymized_at' => now()], ['identity_projection' => 'team_name']] as $bad) {
            $this->assertRejected($table, array_replace($entry, $bad), 4025);
        }
        DB::table($table)->insert($entry);
        $this->assertRejected($table, array_replace($entry, ['source_entry_id' => 2, 'seed' => 2]), 1062);
        $this->assertRejected($table, array_replace($entry, ['final_position' => 2, 'seed' => 2]), 1062);
        $this->assertRejected($table, array_replace($entry, ['final_position' => 2, 'source_entry_id' => 2]), 1062);
        DB::table($table)->insert(array_replace($entry, ['final_position' => 2, 'source_entry_id' => 2, 'seed' => 2,
            'entry_type' => 'team', 'source_player_id' => null, 'source_team_id' => 10, 'position_source' => 'walkover',
            'members_payload' => '[{"player_id":1,"role":"front"},{"player_id":2,"role":"back"}]',
            'identity_projection' => 'team_name', 'public_display_name' => 'Pareja']));

        foreach (CupOfficialEvidenceMigration::TABLES as $evidence) {
            $id = DB::table($evidence)->min('id');
            foreach ([fn () => DB::table($evidence)->where('id', $id)->update(['id' => $id]),
                fn () => DB::table($evidence)->where('id', $id)->delete()] as $mutation) {
                try {
                    $mutation();
                    $this->fail('La evidencia oficial de Copa v2 admitió una mutación.');
                } catch (QueryException $error) {
                    $this->assertSame('45000', $error->errorInfo[0]);
                }
            }
        }
        // The restrictive keys keep the root, the category and the draw while evidence exists.
        foreach (['category_official_results' => $root->id, 'cup_draw_sources' => $draw->id, 'categories' => $category->id] as $parent => $id) {
            try {
                DB::table($parent)->where('id', $id)->delete();
                $this->fail("Se eliminó {$parent} con evidencia oficial de Copa v2.");
            } catch (QueryException $error) {
                $this->assertContains((int) $error->errorInfo[1], [1451, 1644], $parent);
            }
        }
    }

    public function test_create_only_migration_preserves_existing_rows_without_backfill(): void
    {
        [$category] = $this->accreditedCup();
        $root = CategoryOfficialResult::factory()->create(['category_id' => $category->id, 'competition_part' => 'cup']);
        $before = [DB::table('category_official_results')->where('id', $root->id)->sole(), DB::table('cup_draw_sources')->get()];

        $this->dropEvidence();
        (new CupOfficialEvidenceMigration)->up();

        $this->assertEquals($before, [DB::table('category_official_results')->where('id', $root->id)->sole(), DB::table('cup_draw_sources')->get()]);
        foreach (CupOfficialEvidenceMigration::TABLES as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_collision_rejects_replay_and_lost_ack_keeps_unresolved_intent(): void
    {
        $directory = sys_get_temp_dir().'/cup-official-ddl-'.bin2hex(random_bytes(6));
        mkdir($directory, 0700);
        try {
            try {
                (new CupOfficialEvidenceMigration(new ExecutionJournal($directory)))->up();
                $this->fail('Se permitió repetir una migración con sus objetos presentes.');
            } catch (RuntimeException $error) {
                $this->assertStringContainsString('Colisión DDL', $error->getMessage());
            }
            $this->assertSame([], glob($directory.'/*.jsonl'));
            $this->dropEvidence();
            $failed = new class(new ExecutionJournal($directory)) extends CupOfficialEvidenceMigration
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
            $this->assertTrue(DB::getSchemaBuilder()->hasTable('cup_official_sources'));
            $this->assertFalse(DB::getSchemaBuilder()->hasTable('cup_official_participants'));
            try {
                (new CupOfficialEvidenceMigration(new ExecutionJournal($directory)))->up();
                $this->fail('Se permitió el replay tras un ACK perdido.');
            } catch (ExecutionJournalException $error) {
                $this->assertStringContainsString('sin resolver', $error->getMessage());
            }
            $this->assertSame([$journal], glob($directory.'/*.jsonl'));
        } finally {
            // Isolated fixture recovery only. Production recovery requires an operator.
            $this->dropEvidence();
            (new CupOfficialEvidenceMigration)->up();
            foreach (glob($directory.'/*') as $file) {
                unlink($file);
            }
            rmdir($directory);
        }
    }

    private function dropEvidence(): void
    {
        DB::statement('DROP TABLE IF EXISTS cup_official_participants, cup_official_sources');
    }

    private function assertRejected(string $table, array $row, int $errno): void
    {
        try {
            DB::table($table)->insert($row);
            $this->fail('El esquema aceptó una combinación no autorizada.');
        } catch (QueryException $error) {
            $this->assertSame($errno, (int) $error->errorInfo[1], $error->getMessage());
        }
    }
}
