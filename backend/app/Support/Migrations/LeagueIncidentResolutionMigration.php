<?php

namespace App\Support\Migrations;

/** G0.4 CREATE-only append-only evidence of administrative League incident resolutions. */
final class LeagueIncidentResolutionMigration extends CupDrawEvidenceMigration
{
    public const NAME = '2026_12_20_000000_create_league_incident_resolutions';

    public const TABLES = ['league_incident_resolutions'];

    protected const LABEL = 'G0.4';

    protected const TAG = 'g04-1';

    protected const DIRECTORY = 'league-incident';

    protected const SQL = [
        'league_incident_resolutions' => '4cd007d2e5b5ee898cade7320340b484ced15bb109aee17197e043dc16f986dd',
        'immutability' => '9f568930a6b70f45599ff68fa8e37d648ba875d72455cc9f98d54a481849f003',
    ];

    protected const EFFECTIVE = [
        'league_incident_resolutions' => 'ac0cc765dec263f81ed41fd3ee5046d212fe85e70278277b5b4864b30c4ccd9b',
    ];

    protected const FOREIGN_KEYS = [
        'league_incident_resolutions' => [
            ['category_id', 'categories', 'id', 'RESTRICT', 'RESTRICT'],
            ['game_match_id', 'game_matches', 'id', 'RESTRICT', 'RESTRICT'],
            ['reschedule_request_id', 'match_reschedule_requests', 'id', 'RESTRICT', 'RESTRICT'],
            ['result_report_id', 'match_result_reports', 'id', 'RESTRICT', 'RESTRICT'],
        ],
    ];

    protected const PARENTS = ['categories', 'game_matches', 'match_reschedule_requests', 'match_result_reports'];

    protected const PREDECESSOR = CupOfficialEvidenceMigration::NAME;
}
