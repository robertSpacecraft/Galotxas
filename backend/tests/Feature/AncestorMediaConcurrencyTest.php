<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Championship;
use App\Models\Season;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AncestorRaceState;
use Tests\Support\AncestorRaceTestCase;

class AncestorMediaConcurrencyTest extends AncestorRaceTestCase
{
    public static function imageWriters(): array
    {
        $cases = [];
        foreach ([['championship', 'championship'], ['championship', 'category'], ['season', 'season'],
            ['season', 'championship'], ['season', 'category']] as [$kind, $owner]) {
            foreach ([true, false] as $writerFirst) {
                foreach (['api', 'blade'] as $http) {
                    $cases[$kind.'-'.$owner.'-'.($writerFirst ? 'writer' : 'delete').'-'.$http] = [$kind, $owner, $writerFirst, $http];
                }
            }
        }

        return $cases;
    }

    private function imagePayload(string $owner, object $model): array
    {
        $file = UploadedFile::fake()->image('cover.png', 1600, 900);
        $path = $this->directory.'/upload.png';
        copy($file->getPathname(), $path);
        $attributes = match ($owner) {
            'season' => $model->only(['name', 'status', 'start_date', 'end_date']),
            'championship' => $model->only(['season_id', 'name', 'type', 'status', 'registration_status', 'start_date', 'end_date']),
            default => $model->only(['name', 'status', 'gender', 'age_group', 'level']),
        };

        return ['operation' => $owner.'-update', $owner => $model->id,
            'attributes' => $attributes + ['is_public' => false], 'upload' => $path];
    }

    #[DataProvider('imageWriters')]
    public function test_real_uploaded_media_update_and_ancestor_delete(string $kind, string $owner, bool $writerFirst, string $http): void
    {
        $f = $this->writerFixture();
        $h = $this->hierarchy($kind, $f['category']);
        $model = match ($owner) {
            'season' => $h['season'], 'championship' => $h['championship'], default => $f['category']
        };
        $oldKey = $this->cover($model);
        $writer = $this->imagePayload($owner, $model);
        $table = $owner === 'category' ? 'categories' : $owner.'s';
        if ($owner === 'category' && $writerFirst) {
            // The completed UPDATE also owns any implicit parent FK locks.
            // Category X alone does not guarantee that this writer wins.
            $writer['barriers'] = [['contains' => 'update `categories`', 'for_update' => false]];
        }
        $delete = ['operation' => 'delete', 'kind' => $kind, 'root' => $h['root']->id, 'admin' => $f['admin']->id, 'http' => $http];
        $this->evidence['files_initial'] = AncestorRaceState::files($this->directory.'/media');
        [$first, $second, $before, $after] = $this->race($writerFirst ? $writer : $delete, $writerFirst ? $delete : $writer,
            $writerFirst ? $table : 'categories', $writerFirst && $owner === 'category' ? 'championships' : $table);
        [$upload, $deletion] = $writerFirst ? [$first, $second] : [$second, $first];
        $this->assertDelete($deletion, true, $http);
        $this->assertSame([], AncestorRaceState::files($this->directory.'/media'), 'No unowned new files survive a losing upload');
        $this->assertNotContains($model->id, array_column($after[$table], 'id'));
        if ($writerFirst) {
            $this->assertSame('ok', $upload['status'], json_encode($upload['chain'] ?? []));
            $newKey = $upload['image_path'];
            $this->assertNotSame($oldKey, $newKey);
            $last = end($upload['snapshots']);
            $row = array_values(array_filter($last[$table], fn ($r) => (int) $r['id'] === $model->id))[0];
            $this->assertSame($newKey, $row['image_path']);
            $this->assertSame(1, count(array_filter($upload['media_deletes'], fn ($r) => $r['key'] === $oldKey)));
            $this->assertSame(1, count(array_filter($deletion['media_deletes'], fn ($r) => $r['key'] === $newKey)));
            $this->assertSame(0, count(array_filter($deletion['media_deletes'], fn ($r) => $r['key'] === $oldKey)), 'No stale cleanup snapshot');
        } else {
            $this->assertSame('exception', $upload['status']);
            $this->assertSame(ModelNotFoundException::class, $upload['class']);
            $this->assertSame(match ($owner) {
                'season' => Season::class, 'championship' => Championship::class, default => Category::class
            }, $upload['missing_model']);
            $this->assertSame(0, $upload['commits']);
            $this->assertNotEmpty($this->evidence['files_during_wait'], 'The new upload is already stored before the DB wait');
            $this->assertSame(1, count(array_filter($deletion['media_deletes'], fn ($r) => $r['key'] === $oldKey)));
        }
        $this->evidence['classification'] = compact('kind', 'owner', 'writerFirst', 'http');
    }

    public static function sharedOwners(): array
    {
        return [['championship', false], ['season', false], ['championship', true], ['season', true]];
    }

    #[DataProvider('sharedOwners')]
    public function test_shared_key_is_deleted_once_or_retained_for_surviving_managed_owner(string $kind, bool $survivor): void
    {
        $f = $this->writerFixture();
        $h = $this->hierarchy($kind, $f['category']);
        $key = $this->cover($f['category']);
        $this->cover($h['sibling'], $key);
        $this->cover($h['root'], $key);
        if ($survivor) {
            $this->cover(Season::factory()->create(), $key);
        }
        // Another real mutation owns Category first, preserving the shared key.
        $writer = $this->imagePayload('category', $f['category']);
        unset($writer['upload']);
        $writer['barriers'] = [['contains' => 'update `categories`', 'for_update' => false]];
        $delete = ['operation' => 'delete', 'kind' => $kind, 'root' => $h['root']->id, 'admin' => $f['admin']->id, 'http' => 'api'];
        [$mutation, $deletion, $before, $after] = $this->race($writer, $delete, 'categories', 'championships');
        $this->assertSame('ok', $mutation['status']);
        $this->assertDelete($deletion, true, 'api');
        $this->assertSame($survivor, Storage::disk('e6_ancestor_race')->exists($key));
        $this->assertSame($survivor ? 0 : 1, count(array_filter($deletion['media_deletes'], fn ($r) => $r['key'] === $key)));
        $this->evidence['classification'] = compact('kind', 'survivor');
    }

    public function test_shared_old_key_survives_real_upload_that_commits_before_ancestor_delete(): void
    {
        $f = $this->writerFixture();
        $h = $this->hierarchy('championship', $f['category']);
        $key = $this->cover($f['category']);
        $survivor = Season::factory()->create();
        $this->cover($survivor, $key);
        $writer = $this->imagePayload('category', $f['category']);
        $writer['barriers'] = [['contains' => 'update `categories`', 'for_update' => false]];
        $delete = ['operation' => 'delete', 'kind' => 'championship', 'root' => $h['root']->id, 'admin' => $f['admin']->id, 'http' => 'api'];
        [$mutation, $deletion, $before, $after] = $this->race($writer, $delete, 'categories', 'championships');
        $this->assertSame('ok', $mutation['status']);
        $this->assertDelete($deletion, true, 'api');
        $this->assertSame($key, $this->observer()->query('SELECT image_path FROM seasons WHERE id='.$survivor->id)->fetchColumn());
        $this->evidence['finding'] = ['id' => 'C12C-H1', 'severity' => 'HIGH', 'surviving_owner' => $survivor->id,
            'surviving_reference' => $key, 'object_exists' => Storage::disk('e6_ancestor_race')->exists($key),
            'writer_commits' => $mutation['commits'], 'delete_commits' => $deletion['commits']];
        $this->assertTrue(Storage::disk('e6_ancestor_race')->exists($key), 'A surviving managed owner must retain its old shared object');
        $this->evidence['classification'] = ['proof_type' => 'real shared-key upload/delete race', 'surviving_owner' => $survivor->id];
    }

    public static function legacyLocks(): array
    {
        return [['championship', 'api'], ['championship', 'blade'], ['season', 'api'], ['season', 'blade']];
    }

    #[DataProvider('legacyLocks')]
    public function test_real_legacy_slug_update_deadlock_preserves_complete_victim_and_no_destructive_retry(string $kind, string $http): void
    {
        $f = $this->writerFixture();
        $h = $this->hierarchy($kind, $f['category']);
        $f['category']->update(['slug' => 'legacy-'.$f['category']->id]);
        $key = $this->cover($f['category']);
        $writer = $this->imagePayload('category', $f['category']);
        $delete = ['operation' => 'delete', 'kind' => $kind, 'root' => $h['root']->id, 'admin' => $f['admin']->id, 'http' => $http];
        [$mutation, $deletion, $before, $after] = $this->race($writer, $delete, 'categories', 'categories');
        $deadlocks = array_filter($mutation['sql'], fn ($row) => ($row['error']['errno'] ?? null) === 1213);
        $this->assertCount(1, $deadlocks);
        $this->assertSame('exception', $mutation['status']);
        $this->assertSame(ModelNotFoundException::class, $mutation['class']);
        $this->assertSame(Category::class, $mutation['missing_model']);
        $this->assertSame(0, $mutation['commits']);
        $this->assertSame(2, $mutation['begins'], 'Existing non-destructive lifecycle retries once, then finds absence');
        $this->assertSame(2, $mutation['rollbacks']);
        $this->assertDelete($deletion, true, $http);
        $this->assertSame([], AncestorRaceState::files($this->directory.'/media'));
        $this->assertSame($before['game_match_result_revisions'], $after['game_match_result_revisions']);
        $this->assertSame([], array_values(array_filter($mutation['media_deletes'], fn ($row) => $row['key'] === $key)));
        $status = $this->observer()->query('SHOW ENGINE INNODB STATUS')->fetch(\PDO::FETCH_ASSOC);
        $this->assertStringContainsString('LATEST DETECTED DEADLOCK', $status['Status']);
        $this->evidence['innodb_deadlock_status'] = $status;
        $this->evidence['classification'] = ['proof_type' => 'real production Category mutation/ancestor DELETE 1213',
            'kind' => $kind, 'http' => $http, 'victim_connection' => $mutation['connection'],
            'writer_lock_first_but_not_committed_first' => true, 'delete_retries' => 0];
    }

    #[DataProvider('legacyLocks')]
    public function test_real_upload_race_with_controlled_lost_commit_ack_never_cleans_old_media(string $kind, string $http): void
    {
        $f = $this->writerFixture();
        $h = $this->hierarchy($kind, $f['category']);
        $key = $this->cover($f['category']);
        $writer = $this->imagePayload('category', $f['category']);
        $delete = ['operation' => 'delete', 'kind' => $kind, 'root' => $h['root']->id, 'admin' => $f['admin']->id,
            'http' => $http, 'controlled_lost_ack' => true];
        [$deletion, $upload, $before, $after] = $this->race($delete, $writer, 'categories', 'categories');
        $error = $http === 'api' ? $deletion['json']['error'] : $deletion['flash']['ancestor_deletion_diagnostic'];
        $this->assertSame($http === 'api' ? 500 : 302, $deletion['http']);
        $this->assertSame('commit_uncertain', $error['outcome']);
        $this->assertSame($kind.'_deletion_failed', $error['code']);
        $this->assertFalse($error['retryable']);
        $this->assertSame($error['incident_id'], $deletion['diagnostics'][0]['incident_id']);
        $this->assertSame(1, $deletion['begins']);
        $this->assertSame(1, $deletion['commits'], 'The injection follows the real physical COMMIT');
        $this->assertSame([], $deletion['media_deletes']);
        $this->assertSame(ModelNotFoundException::class, $upload['class']);
        $this->assertSame(0, $upload['commits']);
        $this->assertSame([$key], array_keys(AncestorRaceState::files($this->directory.'/media')));
        $this->assertNotContains($h['root']->id, array_column($after[$kind.'s'], 'id'));
        $this->evidence['classification'] = ['proof_type' => 'real race PLUS controlled lost ACK injection',
            'kind' => $kind, 'http' => $http, 'network_ack_loss_reproduced' => false];
    }
}
