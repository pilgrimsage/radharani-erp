<?php
namespace App\Livewire\Sales;

use App\Livewire\Concerns\CancelsSales;
use App\Models\Sales\Sale;
use App\Models\Sales\SalePayment;
use App\Models\Sales\SaleReturn;
use App\Models\Stock\Packet;
use App\Services\SaleCanceller;
use App\Services\SaleReturns;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Component;

/**
 * One sale: its pieces, charges and payments, the balance, and a place to record a further
 * payment. No invoice is generated (8 Oct change list, 12.5): a plain printable bill is offered.
 */
class InvoiceView extends Component
{
    use CancelsSales;

    public Sale $sale;

    public string $mode = 'cash';
    public $amount = '';
    public string $note = '';
    public bool $showReturn = false;
    public array $returnItems = [];
    public ?int $returnPacket = null;
    public string $returnSettlement = 'credit';
    public string $returnReason = '';

    public function mount(Sale $sale)
    {
        $this->sale = $sale;
    }

    // Further payments can clear a balance later, even after the sale is verified.
    public function addPayment(): void
    {
        abort_unless(Auth::user()?->can('sale.create'), 403);
        $this->validate([
            'mode' => ['required', 'in:' . implode(',', array_keys(SalePayment::NEW_MODES))],
            'amount' => ['required', 'numeric', 'min:0.01'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);

        $recorded = DB::transaction(function () {
            $sale = Sale::lockForUpdate()->findOrFail($this->sale->id);
            abort_if($sale->isCancelled(), 422, 'This sale is cancelled.');
            if ((float) $this->amount > $sale->balance + 0.005) {
                $this->addError('amount', 'That is more than the balance of ₹' . number_format($sale->balance, 2) . '.');

                return false;
            }

            $payment = SalePayment::create(['sale_id' => $sale->id, 'mode' => $this->mode, 'amount' => round((float) $this->amount, 2), 'note' => $this->note ?: null, 'user_id' => Auth::id()]);
            \App\Support\MoneyMessages::paymentReceived($sale, $payment);

            return true;
        });
        if (! $recorded) {
            return;
        }
        $this->reset(['amount', 'note']);
        $this->dispatch('toast', message: 'Payment recorded.', type: 'success');
    }

    public function startReturn(): void
    {
        abort_unless(Auth::user()?->can('sale.approve'), 403);
        $this->reset(['returnItems', 'returnPacket', 'returnReason', 'returnSettlement']);
        if ($this->sale->customer?->is_walk_in) {
            $this->returnSettlement = 'cash';
        }
        $this->resetValidation();
        $this->showReturn = true;
    }

    public function recordReturn(SaleReturns $returns): void
    {
        abort_unless(Auth::user()?->can('sale.approve'), 403);
        $this->returnReason = trim($this->returnReason);
        $this->validate([
            'returnItems' => ['required', 'array', 'min:1'],
            'returnItems.*' => ['integer', 'distinct'],
            'returnPacket' => ['required', 'integer'],
            'returnSettlement' => ['required', 'in:' . implode(',', array_keys(SaleReturn::SETTLEMENTS))],
            'returnReason' => ['required', 'string', 'max:255'],
        ]);

        $returns->record($this->sale->id, $this->returnItems, $this->returnPacket, $this->returnSettlement, $this->returnReason);
        $this->showReturn = false;
        $this->dispatch('toast', message: 'Return recorded.', type: 'success');
    }

    public function render()
    {
        $sale = Sale::with(['customer', 'items' => fn ($items) => $items->withTrashed(),
            'creator', 'referrer', 'payments.user', 'cancellation.user', 'returns.items'])->findOrFail($this->sale->id);
        $returned = $sale->returns->flatMap->items->pluck('id')->all();
        $returnable = $sale->items->where('status', 'sold')->whereNull('deleted_at')->whereNotIn('id', $returned);

        return view('livewire.sales.invoice-view', [
            'sale' => $sale, 'modes' => SalePayment::MODES, 'canCancel' => SaleCanceller::allowed($sale),
            'canReturn' => Auth::user()?->can('sale.approve') && $sale->confirmed_by_accountant && ! $sale->isCancelled() && $returnable->isNotEmpty(),
            'returnable' => $returnable,
            'returnAmounts' => $this->showReturn ? app(SaleReturns::class)->amounts($sale) : [],
            'returnPackets' => $this->showReturn ? Packet::with('box')->orderBy('code')->get() : collect(),
            'returnSettlements' => SaleReturn::SETTLEMENTS,
        ])
            ->layout('components.layouts.app', ['title' => "Sale {$sale->bill_number} — Radharani Jewellery"]);
    }
}
