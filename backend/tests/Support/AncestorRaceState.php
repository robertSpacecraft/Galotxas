<?php

namespace Tests\Support;

use PDO;

final class AncestorRaceState
{
    public const TABLES = ['seasons', 'championships', 'categories', 'rounds', 'game_matches',
        'category_entries', 'category_registrations', 'teams', 'team_members', 'players', 'users',
        'championship_registration_requests', 'match_result_reports', 'match_reschedule_requests',
        'category_entry_withdrawals', 'category_entry_withdrawal_matches', 'league_category_geneses',
        'league_generation_manifests', 'category_entry_withdrawal_observations', 'game_match_result_revisions',
        'category_official_results', 'category_official_league_rows', 'category_official_cup_winners',
        'category_official_result_match_snapshots', 'category_official_result_sources', 'category_official_result_participants',
        'category_archive_events', 'cup_renunciations', 'cup_draw_sources', 'cup_withdrawals', 'cup_withdrawal_resolutions',
        'cup_official_sources', 'cup_official_participants'];

    public static function snapshot(PDO $pdo): array
    {
        $state = [];
        foreach (self::TABLES as $table) {
            $state[$table] = $pdo->query("SELECT * FROM `{$table}` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        }

        $state['category_archive_event_matches'] = $pdo->query('SELECT * FROM category_archive_event_matches ORDER BY archive_event_id, game_match_id')
            ->fetchAll(PDO::FETCH_ASSOC);

        $state['category_entry_withdrawal_confirmation_versions'] = $pdo->query(
            'SELECT withdrawal_id, confirmation_version FROM category_entry_withdrawal_confirmation_versions ORDER BY withdrawal_id',
        )->fetchAll(PDO::FETCH_ASSOC);

        return $state;
    }

    public static function files(string $directory): array
    {
        $files = [];
        if (is_dir($directory)) {
            $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS));
            foreach ($iterator as $file) {
                if ($file->isFile()) {
                    $name = substr($file->getPathname(), strlen($directory) + 1);
                    $handle = @fopen($file->getPathname(), 'rb');
                    if ($handle === false) {
                        $files[$name] = 'vanished_during_observation';
                    } else {
                        $hash = hash_init('sha256');
                        hash_update_stream($hash, $handle);
                        $files[$name] = hash_final($hash);
                        fclose($handle);
                    }
                }
            }
        }
        ksort($files);

        return $files;
    }
}
