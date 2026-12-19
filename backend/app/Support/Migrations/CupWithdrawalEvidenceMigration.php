<?php

namespace App\Support\Migrations;

final class CupWithdrawalEvidenceMigration extends CupDrawEvidenceMigration
{
    public const NAME = '2026_12_19_000001_create_cup_withdrawal_evidence';

    public const TABLES = ['cup_withdrawals', 'cup_withdrawal_resolutions'];

    protected const LABEL = 'B4.2';

    protected const TAG = 'b4-2';

    protected const DIRECTORY = 'cup-withdrawal';

    protected const SQL = [
        'cup_withdrawals' => '71f340d6cc43a9db967cbdcc29f4e1d883343f92dfd11d85f91a8634ae3a8832',
        'cup_withdrawal_resolutions' => '91676d24bfc7da108839f97071af9accb697a9fd9b6ebf2529d556e992a59ddb',
        'immutability' => '588adca58867df4e3ac92a21b778e4ede51207f7d16c78d6aa7ec40f7951ba8b',
    ];

    protected const EFFECTIVE = [
        'cup_withdrawals' => '221d4b1b50d3e272fe647e9b449f2a5698de1e8286d2c43586a5088743220f57',
        'cup_withdrawal_resolutions' => '27468bcb5849982e08175e113b8d0aeffd3f1a356ec3c2f451ebd40ca6115cb3',
    ];

    protected const FOREIGN_KEYS = [
        'cup_withdrawals' => [
            ['category_entry_id', 'category_entries', 'id', 'RESTRICT', 'RESTRICT'],
            ['cup_draw_source_id', 'cup_draw_sources', 'id', 'RESTRICT', 'RESTRICT'],
            ['source_game_match_id', 'game_matches', 'id', 'RESTRICT', 'RESTRICT'],
        ],
        'cup_withdrawal_resolutions' => [
            ['first_withdrawal_id', 'cup_withdrawals', 'id', 'RESTRICT', 'RESTRICT'],
            ['game_match_id', 'game_matches', 'id', 'RESTRICT', 'RESTRICT'],
            ['second_withdrawal_id', 'cup_withdrawals', 'id', 'RESTRICT', 'RESTRICT'],
        ],
    ];

    protected const PARENTS = ['category_entries', 'cup_draw_sources', 'game_matches'];

    protected const PREDECESSOR = parent::NAME;
}
