<?php

namespace App\Domain\Aquarium\Contracts;

use App\Domain\Aquarium\Models\Tank;
use App\Domain\Aquarium\Models\TankPlan;
use App\Domain\Aquarium\Models\TankSupplyRestockProposal;
use App\Models\User;

class AccountData
{
    /** @return list<array<string, mixed>> */
    public function tanksFor(User $user): array
    {
        return Tank::ownedBy($user)->orderBy('id')->with([
            'livestock', 'equipment', 'measurements', 'journalEntries', 'supplies.events', 'reminders.occurrences' => fn ($query) => $query->select([
                'id', 'reminder_id', 'due_on', 'state', 'completed_at',
            ]),
        ])->get()->toArray();
    }

    /** @return list<array<string, mixed>> */
    public function plansFor(User $user): array
    {
        return TankPlan::ownedBy($user)->orderBy('id')->with('items')->get()->toArray();
    }

    /** @return list<array<string, mixed>> */
    public function restockProposalsFor(User $user): array
    {
        return TankSupplyRestockProposal::ownedBy($user)
            ->orderBy('id')
            ->get([
                'id', 'order_id', 'order_item_id', 'offer_id', 'shop_id', 'shop_name',
                'catalog_id', 'product_name', 'variant', 'purchased_qty', 'unit',
                'package_amount', 'tank_id', 'supply_id', 'status', 'missing_fields',
                'purchased_at', 'resolved_at', 'created_at',
            ])
            ->toArray();
    }
}
