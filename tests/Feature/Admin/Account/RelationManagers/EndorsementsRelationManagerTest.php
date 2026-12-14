<?php

namespace Tests\Feature\Admin\Account\RelationManagers;

use App\Filament\Admin\Resources\Accounts\Pages\ViewAccount;
use App\Filament\Admin\Resources\Accounts\RelationManagers\EndorsementsRelationManager;
use App\Models\Atc\PositionGroup;
use App\Models\Mship\Account\Endorsement;
use Illuminate\Support\Facades\Gate;
use Livewire\Livewire;
use Tests\Feature\Admin\BaseAdminTestCase;

class EndorsementsRelationManagerTest extends BaseAdminTestCase
{
    public function test_account_viewer_cannot_revoke_or_extend_endorsements()
    {
        $this->actingAsAdminUser(['account.view-insensitive.*']);

        $permanent = $this->createEndorsement();
        $temporary = $this->createEndorsement(now()->addDays(7)->toDateString(), $permanent->account_id);

        Livewire::test(EndorsementsRelationManager::class, [
            'ownerRecord' => $permanent->account,
            'pageClass' => ViewAccount::class,
        ])
            ->assertTableActionHidden('revoke', $permanent)
            ->assertTableActionHidden('edit', $temporary);

        $this->assertFalse(Gate::forUser($this->adminUser)->allows('delete', $permanent));
        $this->assertFalse(Gate::forUser($this->adminUser)->allows('update', $temporary));
        $this->assertNull($permanent->fresh()->expires_at);
    }

    public function test_create_permission_can_revoke_but_not_extend()
    {
        $this->actingAsAdminUser(['endorsement.create.*']);

        $originalExpiry = now()->addDays(7)->toDateString();
        $endorsement = $this->createEndorsement($originalExpiry);

        $component = Livewire::test(EndorsementsRelationManager::class, [
            'ownerRecord' => $endorsement->account,
            'pageClass' => ViewAccount::class,
        ])
            ->assertTableActionHidden('edit', $endorsement)
            ->assertTableActionVisible('revoke', $endorsement);

        $this->assertSame($originalExpiry, $endorsement->fresh()->expires_at->toDateString());

        $component->callTableAction('revoke', $endorsement);

        $this->assertTrue($endorsement->fresh()->expires_at->isPast());
    }

    public function test_temporary_edit_permission_can_extend_but_not_revoke()
    {
        $this->actingAsAdminUser(['endorsement.temporary.edit.*']);

        $endorsement = $this->createEndorsement(now()->addDays(7)->toDateString());
        $newExpiry = now()->addDays(30)->toDateString();

        $component = Livewire::test(EndorsementsRelationManager::class, [
            'ownerRecord' => $endorsement->account,
            'pageClass' => ViewAccount::class,
        ])
            ->assertTableActionHidden('revoke', $endorsement)
            ->assertTableActionVisible('edit', $endorsement);

        $this->assertTrue($endorsement->fresh()->expires_at->isFuture());

        $component->callTableAction('edit', $endorsement, ['expires_at' => $newExpiry]);

        $this->assertSame($newExpiry, $endorsement->fresh()->expires_at->toDateString());
    }

    private function createEndorsement(?string $expiresAt = null, ?int $accountId = null): Endorsement
    {
        return Endorsement::factory()->createQuietly([
            ...($accountId ? ['account_id' => $accountId] : []),
            'endorsable_type' => PositionGroup::class,
            'endorsable_id' => PositionGroup::factory(),
            'expires_at' => $expiresAt,
            'created_by' => $this->adminUser->id,
        ]);
    }
}
