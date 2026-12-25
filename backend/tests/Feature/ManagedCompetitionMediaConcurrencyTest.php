<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Championship;
use App\Models\Season;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\AncestorRaceState;
use Tests\Support\AncestorRaceTestCase;

/** Shared legacy keys, real production uploads and HTTP DELETE, independent PDOs. */
class ManagedCompetitionMediaConcurrencyTest extends AncestorRaceTestCase
{
    public static function sharedMediaRaces(): array
    {
        $cases = AncestorMediaConcurrencyTest::imageWriters();
        foreach ([true, false] as $writerFirst) {
            foreach (['api', 'blade'] as $http) {
                $cases['category-category-'.($writerFirst ? 'writer' : 'delete').'-'.$http] = ['category', 'category', $writerFirst, $http];
            }
        }

        return $cases;
    }

    #[DataProvider('sharedMediaRaces')]
    public function test_shared_old_key_survives_upload_and_each_protected_delete_in_both_orders(string $kind, string $owner, bool $writerFirst, string $http): void
    {
        $f = $this->writerFixture();
        $h = $this->hierarchy($kind === 'category' ? 'championship' : $kind, $f['category']);
        $root = $kind === 'category' ? $f['category'] : $h['root'];
        $entity = match ($owner) {
            'season' => $h['season'], 'championship' => $h['championship'], default => $f['category'],
        };
        $key = $this->cover($entity);
        $survivor = Season::factory()->create();
        $this->cover($survivor, $key);
        $image = UploadedFile::fake()->image('replacement.png', 800, 450);
        $path = $this->directory.'/replacement.png';
        copy($image->getPathname(), $path);
        $attributes = match ($owner) {
            'season' => $entity->only(['name', 'status', 'start_date', 'end_date']),
            'championship' => $entity->only(['season_id', 'name', 'type', 'status', 'registration_status', 'start_date', 'end_date']),
            default => $entity->only(['name', 'status', 'gender', 'age_group', 'level']),
        };
        $writer = ['operation' => $owner.'-update', $owner => $entity->id,
            'attributes' => $attributes + ['is_public' => false], 'upload' => $path];
        if ($owner === 'category' && $writerFirst) {
            $writer['barriers'] = [['contains' => 'update `categories`', 'for_update' => false]];
        }
        $delete = ['operation' => 'delete', 'kind' => $kind, 'root' => $root->id, 'admin' => $f['admin']->id, 'http' => $http];
        $table = $owner === 'category' ? 'categories' : $owner.'s';
        $this->evidence['files_initial'] = AncestorRaceState::files($this->directory.'/media');
        [$first, $second, $before, $after] = $this->race($writerFirst ? $writer : $delete, $writerFirst ? $delete : $writer,
            $writerFirst ? $table : 'categories', $writerFirst && $owner === 'category' && $kind !== 'category' ? 'championships' : $table);
        [$upload, $deletion] = $writerFirst ? [$first, $second] : [$second, $first];
        $this->assertDelete($deletion, true, $http);
        $this->assertSame($key, $this->observer()->query('SELECT image_path FROM seasons WHERE id='.$survivor->id)->fetchColumn());
        $this->assertSame([$key], array_keys(AncestorRaceState::files($this->directory.'/media')), 'Only the surviving shared object remains');
        $this->assertSame([], array_values(array_filter([...$upload['media_deletes'], ...$deletion['media_deletes']], fn ($r) => $r['key'] === $key)));
        if ($writerFirst) {
            $this->assertSame('ok', $upload['status']);
            $this->assertSame(1, $upload['commits']);
            $this->assertCount(1, array_filter($deletion['media_deletes'], fn ($r) => $r['key'] === $upload['image_path']));
        } else {
            $this->assertSame('exception', $upload['status']);
            $this->assertSame(ModelNotFoundException::class, $upload['class']);
            $this->assertSame(match ($owner) {
                'season' => Season::class, 'championship' => Championship::class, default => Category::class,
            }, $upload['missing_model']);
            $this->assertSame(0, $upload['commits']);
            $this->assertNotEmpty($upload['media_deletes'], 'The losing new upload is compensated');
        }
        $this->evidence['classification'] = ['proof_type' => 'real shared-key production upload / protected HTTP DELETE with InnoDB wait',
            'kind' => $kind, 'owner' => $owner, 'writerFirst' => $writerFirst, 'http' => $http, 'survivor' => $survivor->id];
    }
}
