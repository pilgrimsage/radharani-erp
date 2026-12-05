<?php
namespace App\Livewire\Sales;

use App\Livewire\Concerns\WithDataTable;
use App\Support\MessageTemplates;
use Illuminate\Validation\Rule;
use App\Models\Sales\Sale;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

/**
 * Verification marks pieces sold and queues the confirmation. If the admin
 * has a Tally number, it replaces the holding reference at verification.
 */
class SaleVerificationQueue extends Component
{
    use WithDataTable, \App\Livewire\Concerns\CancelsSales;

    protected function sortableColumns(): array
    {
        return [
            'invoice' => 'id',
            'total' => 'total',
            'created' => 'created_at',
        ];
    }

    protected function defaultSort(): array
    {
        return ['created', 'desc'];
    }

    public ?int $verifyingId = null;
    public bool $showVerify = false;
    public string $tallyNumber = '';
    public bool $withoutTallyNumber = false;

    public function startVerify(int $saleId): void
    {
        abort_unless(Auth::user()?->can('sale.approve'), 403);
        $this->verifyingId = Sale::notCancelled()->where('confirmed_by_accountant', false)->findOrFail($saleId)->id;
        $this->tallyNumber = '';
        $this->withoutTallyNumber = false;
        $this->resetValidation();
        $this->showVerify = true;
    }

    public function verify(): void
    {
        abort_unless(Auth::user()?->can('sale.approve'), 403);

        $this->tallyNumber = $this->withoutTallyNumber ? '' : trim($this->tallyNumber);
        $this->resetValidation('tallyNumber');
        if (! $this->withoutTallyNumber) {
            $this->validate([
                'tallyNumber' => ['required', 'string', 'max:50', Rule::unique('sales', 'invoice_number')],
            ], [
                'tallyNumber.required' => 'Enter the bill number from Tally.',
                'tallyNumber.unique' => 'This Tally bill number is already on another sale.',
            ], ['tallyNumber' => 'Tally bill number']);
        }

        $verified = DB::transaction(function () {
            $sale = Sale::with('items', 'customer')->lockForUpdate()->findOrFail($this->verifyingId);
            if ($sale->confirmed_by_accountant || $sale->isCancelled()) {
                return false;
            }

            $sale->update([
                'confirmed_by_accountant' => true,
                'verified_without_tally' => $this->withoutTallyNumber,
                'invoice_number' => $this->withoutTallyNumber ? $sale->invoice_number : $this->tallyNumber,
            ]);

            $sale->items->where('status', 'reserved')->each(fn ($item) => $item->update(['status' => 'sold']));

            // A sale that delivers a custom order completes that order.
            \App\Models\Orders\Order::where('converted_sale_id', $sale->id)->whereIn('status', ['placed', 'confirmed', 'ready'])->get()->each->update(['status' => 'delivered']);

            // The walk-in customer has no number to send a confirmation to.
            if (! $sale->customer?->is_walk_in) {
                MessageTemplates::queue('sale_confirmation', $sale->customer, MessageTemplates::saleConfirmation($sale->fresh('payments')), 'sale', $sale->id);
            }

            return true;
        });

        $this->showVerify = false;
        if ($verified) {
            $this->dispatch('toast', message: $this->withoutTallyNumber ? 'Sale verified without a Tally bill number.' : "Sale verified as Tally bill {$this->tallyNumber}.", type: 'success');
        }
        $this->reset(['verifyingId', 'tallyNumber', 'withoutTallyNumber']);
    }

    public function render()
    {
        $query = Sale::with('customer', 'creator', 'items')->withSum('payments', 'amount')
            ->where('confirmed_by_accountant', false)->notCancelled()
            ->when($this->search, fn ($q) => $q->where(fn ($q) => $q->where('id', ltrim($this->search, '#'))
                ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$this->search}%")->orWhere('phone', 'like', "%{$this->search}%"))));

        return view('livewire.sales.sale-verification-queue', [
            'pending' => $this->applySorting($query)->paginate($this->perPageValue()),
        ])->layout('components.layouts.app', ['title' => 'Sale Verification Queue — Radharani Jewellery']);
    }
}
