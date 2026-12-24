<?php

namespace App\Support\Migrations;

/** B4.3b CREATE-only persistence of the official Cup v2 aggregate. */
class CupOfficialEvidenceMigration extends CupDrawEvidenceMigration
{
    public const NAME = '2026_12_19_000002_create_cup_official_evidence';

    public const TABLES = ['cup_official_sources', 'cup_official_participants'];

    protected const LABEL = 'B4.3b';

    protected const TAG = 'b4-3';

    protected const DIRECTORY = 'cup-official-v2';

    protected const SQL = [
        'cup_official_sources' => 'e44b6d658e50109968baf841bb5282ee2f4330708be5e513d2f0b9c86195300e',
        'cup_official_participants' => '05cde6101e217370b72fa57e4f18ed12f61b48301d7293a61acbfe435bf6217f',
        'immutability' => '76e5ed12ae7e09586e72009eee62ce78801c035a66212c974907ec6209ef4427',
    ];

    protected const EFFECTIVE = [
        'cup_official_sources' => '9666d077539a0ec6bce83c473145b7e1d1ed1040aabc5144da1b92aebf274a4a',
        'cup_official_participants' => 'e2cdedb0347cf828a57fe2c2e99eca759d439b734c8c0a9b04b876ab4dff2ac2',
    ];

    protected const FOREIGN_KEYS = [
        'cup_official_sources' => [
            ['category_id', 'categories', 'id', 'RESTRICT', 'RESTRICT'],
            ['cup_draw_source_id', 'cup_draw_sources', 'id', 'RESTRICT', 'RESTRICT'],
            ['official_result_id', 'category_official_results', 'id', 'RESTRICT', 'RESTRICT'],
        ],
        'cup_official_participants' => [
            ['official_result_id', 'category_official_results', 'id', 'RESTRICT', 'RESTRICT'],
        ],
    ];

    protected const PARENTS = ['categories', 'category_official_results', 'cup_draw_sources'];

    protected const PREDECESSOR = CupWithdrawalEvidenceMigration::NAME;
}
