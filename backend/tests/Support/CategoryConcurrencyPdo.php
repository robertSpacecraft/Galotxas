<?php

namespace Tests\Support;

use Closure;
use PDO;
use PDOStatement;

/** Test instrumentation only: observes real statements without application listeners. */
class CategoryConcurrencyPdo extends PDO
{
    public ?Closure $afterStatement = null;

    public ?Closure $beforeBegin = null;

    public ?Closure $afterBegin = null;

    public array $sql = [];

    public array $committedSnapshots = [];

    public int $begins = 0;

    public int $commits = 0;

    public int $rollbacks = 0;

    public int $categoryId = 0;

    public function __construct()
    {
        parent::__construct('mysql:host=test-db;dbname=galotxas_testing', 'galotxas_test', 'galotxas_test', [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false,
            PDO::ATTR_STATEMENT_CLASS => [CategoryConcurrencyStatement::class, [$this]],
        ]);
    }

    public function beginTransaction(): bool
    {
        $this->begins++;
        ($this->beforeBegin)?->__invoke($this);
        $result = parent::beginTransaction();
        ($this->afterBegin)?->__invoke($this);

        return $result;
    }

    public function commit(): bool
    {
        $snapshot = [];
        foreach (['categories', 'rounds', 'game_matches', 'category_entries', 'category_registrations', 'teams',
            'match_result_reports', 'match_reschedule_requests', 'game_match_result_revisions',
            'category_entry_withdrawals', 'category_entry_withdrawal_matches', 'category_official_results',
            'team_members', 'players', 'users', 'championship_registration_requests', 'league_generation_manifests',
            'category_entry_withdrawal_observations', 'category_official_league_rows', 'category_official_cup_winners',
            'category_official_result_match_snapshots'] as $table) {
            $snapshot[$table] = $this->query("SELECT * FROM `{$table}` ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
        }
        $result = parent::commit();
        $this->commits++;
        $this->committedSnapshots[] = $snapshot;

        return $result;
    }

    public function rollBack(): bool
    {
        $this->rollbacks++;

        return parent::rollBack();
    }
}

class CategoryConcurrencyStatement extends PDOStatement
{
    protected function __construct(private readonly CategoryConcurrencyPdo $owner) {}

    public function execute(?array $params = null): bool
    {
        $this->owner->sql[] = $this->queryString;
        $result = parent::execute($params);
        ($this->owner->afterStatement)?->__invoke($this->queryString);

        return $result;
    }
}
