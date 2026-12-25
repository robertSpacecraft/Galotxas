<?php

namespace App\Support\Migrations;

/** Closed list of the ten withdrawal migrations accredited in G0.5c.3. */
final class WithdrawalMigrationPlan
{
    /** Last migration deployed before the plan. */
    public const BASELINE = '2026_11_05_000000_normalize_league_round_metadata';

    /** Server patches whose SHOW CREATE TABLE has been rehearsed. A new one is added only with its evidence. */
    public const REVIEWED_VERSIONS = ['11.4.10', '11.4.12'];

    /** Migration => tables it creates, in execution order. */
    public const MIGRATIONS = [
        '2026_11_08_000000_create_category_entry_withdrawals_tables' => [
            'category_entry_withdrawals',
            'category_entry_withdrawal_matches',
        ],
        '2026_11_14_000000_create_league_provenance_tables' => [
            'league_category_geneses',
            'league_generation_manifests',
            'category_entry_withdrawal_observations',
        ],
        '2026_11_15_000000_create_game_match_result_revisions_table' => [
            'game_match_result_revisions',
        ],
        '2026_12_15_000000_add_category_administrative_archive' => [
            'category_archive_events',
            'category_archive_event_matches',
        ],
        '2026_12_16_000000_create_withdrawal_confirmation_versions' => [
            'category_entry_withdrawal_confirmation_versions',
        ],
        '2026_12_18_000000_create_league_official_evidence' => [
            'category_official_result_sources',
            'category_official_result_participants',
        ],
        '2026_12_19_000000_create_cup_draw_evidence' => [
            'cup_renunciations',
            'cup_draw_sources',
        ],
        '2026_12_19_000001_create_cup_withdrawal_evidence' => [
            'cup_withdrawals',
            'cup_withdrawal_resolutions',
        ],
        '2026_12_19_000002_create_cup_official_evidence' => [
            'cup_official_sources',
            'cup_official_participants',
        ],
        '2026_12_20_000000_create_league_incident_resolutions' => [
            'league_incident_resolutions',
        ],
    ];

    /** This migration also projects categories.archived_at, as its last step. */
    public const ARCHIVE = '2026_12_15_000000_add_category_administrative_archive';

    public const ARCHIVED_AT = "  `archived_at` datetime(6) DEFAULT NULL,\n";

    public const TRIGGERS = 22;

    /**
     * SHOW CREATE TABLE and triggers of each table without its random execution
     * token. Same values as SCHEMA_SHA256 in scripts/acceptance-db.py.
     */
    public const SCHEMA_SHA256 = [
        'category_entry_withdrawals' => 'a982cb96970edbd28d179c8f8ee1c402c234fade487b6cb05439bc4bd9bff3d8',
        'category_entry_withdrawal_matches' => 'df0981f3949491097a570020a13fa2151009c9a4f90a9b07e5938ebc4b96d626',
        'league_category_geneses' => '23ecc04c8a19a42c02e312073a1ca250f9c1abf2089522c29be7c1b52a8c0d75',
        'league_generation_manifests' => 'd62eb983be9f98ab7bb8333c94c4f50c5e67d82a2950dc6d81bad47b8a3be4f9',
        'category_entry_withdrawal_observations' => '9af6ea30ef0f48a4dabcad051f03123175dbbe47a0597435080d05e42628956e',
        'game_match_result_revisions' => '59e306e823ac4566ad35047205238a5ec65c723e98f3402d67badc83bab394e4',
        'category_archive_events' => '98a5fc608fe7915d05c18eeb3d7a8385c9b7f3a2a80b8332ea357b449237a951',
        'category_archive_event_matches' => '676c16d479480e59f54d5f230beeeae8689e88b5cebcffe9cb82e81157307dbf',
        'category_entry_withdrawal_confirmation_versions' => 'd4c41a6ad69812176e32bc233cee70d5ecf656b085d3cf467e64a89a14bac9fb',
        'category_official_result_sources' => '2ea7f0a3b99a718c293690b095dea7a19bd58bf5ebb5a5376f98588a7f138c7f',
        'category_official_result_participants' => 'c0c0d387e8f1f1a904a9ed2a78e36bb0c246b4407b9c87df1c400b1c9232abd4',
        'cup_renunciations' => '6cd01daee93500d53df06e459c0aa6f8454c6eb2e09558d9e5161f0bf0e27968',
        'cup_draw_sources' => '670a152f5730a2fbe4372b90d9f2f73898f4876094585ea452df04c3a2c44f6c',
        'cup_withdrawals' => 'f55f1c9d4437c0323a6027ac9be308c2785fe0b44f5f998d02573d5cb8374040',
        'cup_withdrawal_resolutions' => '6f180115ef73b0056082f597cbb32332698140449b97cb331db92b62930fb35c',
        'cup_official_sources' => 'b1fbca3e3f493298f6a3aa94fc970e882840ab7e754d5865497e853d240fa116',
        'cup_official_participants' => 'da62a277afc2f8be25332949659d2378094b1976f45d9f48f9d652436cdc10be',
        'league_incident_resolutions' => 'f8047e2baa9e16cb81469d1e7680bf8e2d82c6c598f41004e9501cdb1d3f7bbf',
    ];

    /** @return list<string> */
    public static function tables(): array
    {
        return array_merge(...array_values(self::MIGRATIONS));
    }
}
