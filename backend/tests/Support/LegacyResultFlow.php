<?php

namespace Tests\Support;

use App\Enums\GameMatchStatus;
use App\Enums\MatchResultReportStatus;
use App\Models\GameMatch;
use App\Models\MatchResultReport;
use App\Models\User;
use App\Services\GameMatchResultRevisionWriter;
use App\Services\MatchResultReportService;
use Illuminate\Support\Facades\DB;

/**
 * Historical two-step flow, retired by R1 (ADR-064). No application route can
 * create a pending report any more, so fixtures reproduce exactly what the
 * former writer persisted. The rival's answer always uses the real service.
 */
final class LegacyResultFlow
{
    public static function report(GameMatch $match, User $user, int $home, int $away, ?string $comment = null): MatchResultReport
    {
        return MatchResultReport::query()->where('game_match_id', $match->id)->exists()
            ? app(MatchResultReportService::class)->submitReport($match->fresh(), $user, $home, $away, $comment)
            : self::pending($match, $user, $home, $away, $comment);
    }

    /** $journal = false reproduces a report older than the result journal. */
    public static function pending(GameMatch $match, User $user, int $home, int $away, ?string $comment = null, bool $journal = true): MatchResultReport
    {
        return DB::transaction(function () use ($match, $user, $home, $away, $comment, $journal): MatchResultReport {
            $writer = app(GameMatchResultRevisionWriter::class);
            $locked = GameMatch::query()->with(['round', 'homeEntry.team.players', 'awayEntry.team.players'])->findOrFail($match->id);
            $before = $writer->before($locked);
            $player = $user->player;
            $isHome = $locked->homeEntry->player_id === $player->id
                || $locked->homeEntry->team?->players->contains('id', $player->id);
            $report = MatchResultReport::query()->create([
                'game_match_id' => $locked->id, 'user_id' => $user->id, 'player_id' => $player->id,
                'side' => $isHome ? 'home' : 'away', 'home_score' => $home, 'away_score' => $away,
                'status' => MatchResultReportStatus::SUBMITTED->value, 'comment' => $comment,
            ]);
            $locked->update(['status' => GameMatchStatus::SUBMITTED->value, 'submitted_by' => $user->id,
                'validated_by' => null, 'home_score' => null, 'away_score' => null, 'winner_entry_id' => null]);
            if ($journal) {
                $writer->append($locked, $before, 'report_submitted', $user, ['report_id' => $report->id]);
            }

            return $report;
        });
    }
}
