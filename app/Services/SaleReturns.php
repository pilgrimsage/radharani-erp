<?php

namespace App\Services;

use App\Models\Customer\CustomerAdvance;
use App\Models\Location;
use App\Models\Movement\Movement;
use App\Models\Sales\Sale;
use App\Models\Sales\SaleReturn;
use App\Models\Stock\Item;
use App\Models\Stock\Packet;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SaleReturns
{
    public function amounts(Sale $sale): array
    {
        $items = $sale->items->sortBy('id');
        $weights = $items->mapWithKeys(fn ($item) => [$item->id => max(0, (float) $item->pivot->price_at_sale)]);
        $totalWeight = $weights->sum();
        if ($totalWeight <= 0) {
            $weights = $weights->map(fn () => 1);
            $totalWeight = $weights->sum();
        }

        $cents = max(0, (int) round((float) $sale->total * 100));
        $allocated = 0;
        $cumulativeWeight = 0;
        $amounts = [];
        foreach ($weights as $id => $weight) {
            $cumulativeWeight += $weight;
            $next = (int) round($cents * $cumulativeWeight / $totalWeight);
            $amounts[$id] = ($next - $allocated) / 100;
            $allocated = $next;
        }

        return $amounts;
    }

    public function record(int $saleId, array $itemIds, int $packetId, string $settlement, string $reason): SaleReturn
    {
        abort_unless(Auth::user()?->can('sale.approve'), 403);
        validator(['settlement' => $settlement, 'reason' => $reason], [
            'settlement' => ['required', 'in:' . implode(',', array_keys(SaleReturn::SETTLEMENTS))],
            'reason' => ['required', 'string', 'max:255'],
        ])->validate();

        return DB::transaction(function () use ($saleId, $itemIds, $packetId, $settlement, $reason) {
            $sale = Sale::with(['items' => fn ($items) => $items->withTrashed(), 'payments', 'returns.items', 'customer'])
                ->lockForUpdate()->findOrFail($saleId);
            if (! $sale->confirmed_by_accountant || $sale->isCancelled()) {
                throw ValidationException::withMessages(['returnItems' => 'Only verified sales can be returned.']);
            }

            $itemIds = array_unique(array_map('intval', $itemIds));
            $returned = $sale->returns->flatMap->items->pluck('id')->all();
            $items = Item::whereKey($itemIds)->orderBy('id')->lockForUpdate()->get();
            $amounts = $this->amounts($sale);
            if (! $itemIds || count($itemIds) !== $items->count() || array_diff($itemIds, array_keys($amounts))
                || array_intersect($itemIds, $returned) || $items->contains(fn ($item) => $item->status !== 'sold')) {
                throw ValidationException::withMessages(['returnItems' => 'Select sold pieces from this bill that have not already been returned.']);
            }

            $packet = Packet::lockForUpdate()->find($packetId);
            $vault = $packet ? Location::active()->where('type', 'vault')->find(Location::vaultOf('packet', $packet->id)) : null;
            $latest = $packet ? Location::latestVaultMove('packet', $packet->id) : null;
            if (! $vault || $latest?->movement_type === 'vault_out' || ($packet->box_id && ! $packet->box()->exists())) {
                throw ValidationException::withMessages(['returnPacket' => 'Choose a packet currently kept in an active vault.']);
            }

            $amount = round(array_sum(array_intersect_key($amounts, array_flip($itemIds))), 2);
            $previousSettlement = (float) $sale->returns->sum('settlement_amount');
            $paid = $sale->paid;
            $settle = round(max(0, min($amount, $amount - $sale->balance, $paid - $previousSettlement)), 2);
            if ($settle > 0 && $settlement === 'credit' && $sale->customer->is_walk_in) {
                throw ValidationException::withMessages(['returnSettlement' => 'Choose a refund for a walk-in sale. Customer credit needs a customer account.']);
            }
            if ($settle > 0 && $settlement !== 'credit') {
                $tender = (float) $sale->payments->whereIn('mode', ['cash', 'bank', 'upi', 'card', 'cheque'])->sum('amount');
                $available = $tender - $previousSettlement;
                if ($settle > max(0, $available) + 0.005) {
                    throw ValidationException::withMessages(['returnSettlement' => 'The payout exceeds the remaining money paid on this sale. Choose customer credit.']);
                }
            }
            if ($settle > 0 && $settlement === 'cash' && $settle > app(CashBook::class)->balance('main', CashBook::today()) + 0.005) {
                throw ValidationException::withMessages(['returnSettlement' => 'The Main cash book has insufficient cash for this refund.']);
            }

            $return = $sale->returns()->create([
                'packet_id' => $packet->id, 'location_id' => $vault->id, 'user_id' => Auth::id(),
                'amount' => $amount, 'settlement_amount' => $settle, 'settlement' => $settlement,
                'reason' => $reason, 'created_at' => now(),
            ]);
            if ($settle > 0 && $settlement === 'credit') {
                CustomerAdvance::create([
                    'customer_id' => $sale->customer_id, 'kind' => 'received', 'amount' => $settle,
                    'sale_id' => $sale->id, 'occasion' => 'Sale return', 'note' => "Sale return #{$return->id}",
                    'user_id' => Auth::id(),
                ]);
            }
            foreach ($items as $item) {
                $return->items()->attach($item->id, ['amount' => $amounts[$item->id]]);
                $item->update(['packet_id' => $packet->id, 'status' => 'in_stock']);
                Movement::create([
                    'trackable_type' => 'item', 'trackable_id' => $item->id, 'movement_type' => 'vault_in',
                    'location_id' => $vault->id, 'user_id' => Auth::id(), 'purpose_label' => "Sale return #{$return->id}",
                ]);
            }

            return $return;
        });
    }
}
