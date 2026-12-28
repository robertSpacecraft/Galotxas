<?php

namespace Tests\Feature;

use App\Models\Category;
use App\Models\Championship;
use App\Models\Season;
use App\Models\User;
use App\Services\CategoryMutationService;
use App\Services\ChampionshipMutationService;
use Illuminate\Foundation\Testing\DatabaseTruncation;
use Illuminate\Validation\ValidationException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Concerns\AssertsNotifications;
use Tests\Concerns\CleansTruncatedDatabase;
use Tests\TestCase;

/** 6.D-G3, G2-N2: a first publication is only dated under a branch that is still public. */
class CompetitionPublicationConcurrencyTest extends TestCase
{
    use AssertsNotifications;
    use CleansTruncatedDatabase;
    use DatabaseTruncation;

    private User $admin;

    private Season $season;

    private Championship $championship;

    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->admin()->create(['active' => true]);
        $this->season = Season::factory()->publiclyVisible()->create();
        $this->championship = Championship::factory()->publiclyVisible()->create(['season_id' => $this->season->id]);
        $this->category = Category::factory()->create(['championship_id' => $this->championship->id]);
    }

    public static function branches(): array
    {
        return [
            'category, season hidden' => ['category', 'season'],
            'category, championship hidden' => ['category', 'championship'],
            'championship, season hidden' => ['championship', 'season'],
        ];
    }

    /** The parent was public when the request was validated and is hidden before it is persisted. */
    #[DataProvider('branches')]
    public function test_the_service_does_not_trust_an_earlier_validation(string $child, string $parent): void
    {
        if ($child === 'championship') {
            $this->championship->forceFill(['is_public' => false])->save();
        }
        $this->{$parent}->forceFill(['is_public' => false])->save();

        foreach ([true, false] as $existing) {
            $this->assertThrows(fn () => $child === 'category' ? $this->mutateCategory($existing) : $this->mutateChampionship($existing), ValidationException::class);
        }
        $this->assertSame([false, null], [$this->{$child}->fresh()->is_public, $this->{$child}->fresh()->published_at]);
        $this->assertDatabaseCount('categories', 1);
        $this->assertDatabaseCount('championships', 1);
    }

    #[DataProvider('branches')]
    public function test_a_publication_waits_for_a_simultaneous_hiding_and_is_rejected(string $child, string $parent): void
    {
        if ($child === 'championship') {
            $this->championship->forceFill(['is_public' => false])->save();
        }
        // The worker validates while the hiding is still uncommitted, so its request is accepted at first.
        [$worker] = $this->raceFor($parent.'s', $this->{$parent}->id, ['user' => $this->admin->id, 'request' => $this->publication($child)], 1,
            fn () => $this->{$parent}->forceFill(['is_public' => false])->save());

        $this->assertStringContainsString('status:422', $worker->getOutput());
        $this->assertStringContainsString('"is_public"', $worker->getOutput());
        $this->assertSame([false, null], [$this->{$child}->fresh()->is_public, $this->{$child}->fresh()->published_at]);
    }

    public function test_a_hiding_that_waits_for_the_publication_finds_it_already_dated(): void
    {
        $hiding = ['PUT', '/api/v1/admin/seasons/'.$this->season->id, ['name' => $this->season->name, 'status' => $this->season->status->value,
            'is_public' => false, 'start_date' => null, 'end_date' => null]];
        [$worker] = $this->raceFor('seasons', $this->season->id, ['user' => $this->admin->id, 'request' => $hiding], 1, fn () => $this->mutateCategory(true));

        $this->assertStringContainsString('status:200', $worker->getOutput());
        $this->assertFalse($this->season->fresh()->is_public);
        $this->assertNotNull($this->category->fresh()->published_at);
    }

    public function test_editing_what_was_already_public_under_a_hidden_branch_changes_neither_date_nor_visibility(): void
    {
        $this->category->forceFill(['is_public' => true])->save();
        $this->season->forceFill(['is_public' => false])->save();
        $this->mutateCategory(true);
        $this->assertSame([true, null], [$this->category->fresh()->is_public, $this->category->fresh()->published_at]);
    }

    /** @return array{string, string, array<string, mixed>} */
    private function publication(string $child): array
    {
        return $child === 'category'
            ? ['PUT', '/api/v1/admin/categories/'.$this->category->id, $this->categoryData()]
            : ['PUT', '/api/v1/admin/championships/'.$this->championship->id, $this->championshipData()];
    }

    private function mutateCategory(bool $existing): Category
    {
        $service = app(CategoryMutationService::class);

        return $existing ? $service->update($this->category, $this->categoryData()) : $service->create($this->championship, $this->categoryData(), actor: $this->admin);
    }

    private function mutateChampionship(bool $existing): Championship
    {
        $service = app(ChampionshipMutationService::class);

        return $existing ? $service->update($this->championship, $this->championshipData()) : $service->create($this->championshipData());
    }

    private function categoryData(): array
    {
        return ['name' => 'Categoría', 'gender' => 'male', 'age_group' => 'open', 'status' => 'pending', 'is_public' => true];
    }

    private function championshipData(): array
    {
        return ['season_id' => $this->season->id, 'name' => 'Campeonato', 'type' => $this->championship->type->value, 'status' => 'pending',
            'is_public' => true, 'registration_status' => 'closed'];
    }
}
