<?php

namespace Tests\Feature\Training\SoloEndorsement\Pages;

use App\Filament\Training\Pages\Endorsements\Tables\ResourceTable;
use App\Filament\Training\Resources\SoloEndorsements\SoloEndorsementResource;
use App\Models\Atc\Position;
use App\Models\Mship\Account\Endorsement;
use Livewire\Livewire;
use Tests\Feature\TrainingPanel\BaseTrainingPanelTestCase;

class ListSoloEndorsementPageTest extends BaseTrainingPanelTestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Livewire::actingAs($this->panelUser);
    }

    public function test_displays_solo_endorsements_with_expiry_filtered_by_status()
    {
        $this->panelUser->givePermissionTo('endorsement.view.*');

        $soloEndorsement = Endorsement::factory()->create([
            'endorsable_type' => Position::class,
            'endorsable_id' => Position::factory(),
            'expires_at' => now()->addDays(1),
        ]);

        $expiredSoloEndorsement = Endorsement::factory()->create([
            'endorsable_type' => Position::class,
            'endorsable_id' => Position::factory(),
            'expires_at' => now()->subDays(1),
        ]);

        $soloEndorsementWithoutExpiry = Endorsement::factory()->create([
            'endorsable_type' => Position::class,
            'endorsable_id' => Position::factory(),
            'expires_at' => null,
        ]);

        // Only active solo endorsements (with an expiry) are shown by default.
        $component = Livewire::test(ResourceTable::class, ['resource' => SoloEndorsementResource::class])
            ->assertSee($soloEndorsement->account->name)
            ->assertDontSee($expiredSoloEndorsement->account->name)
            ->assertDontSee($soloEndorsementWithoutExpiry->account->name);

        $component->filterTable('expires_at', false)
            ->assertSee($expiredSoloEndorsement->account->name)
            ->assertDontSee($soloEndorsement->account->name)
            ->assertDontSee($soloEndorsementWithoutExpiry->account->name);

        $component->filterTable('expires_at', null)
            ->assertSee($soloEndorsement->account->name)
            ->assertSee($expiredSoloEndorsement->account->name)
            ->assertDontSee($soloEndorsementWithoutExpiry->account->name);
    }
}
