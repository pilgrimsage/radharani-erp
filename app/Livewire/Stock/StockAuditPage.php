<?php
namespace App\Livewire\Stock;

use App\Models\Stock\Box;
use App\Models\Stock\Item;
use App\Models\Stock\StockAudit;
use App\Support\StockLookup;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Livewire\Attributes\Url;
use Livewire\Component;

/**
 * Stock audit (8 Oct change list, 4.6): take a box, scan every piece in it. Pieces the system
 * expects and you scanned are present; expected but not scanned are missing; scanned but not
 * expected are extra. Saving keeps the result as an audit record (who, when, discrepancies).
 */
class StockAuditPage extends Component
{
    #[Url(as: 'box', except: null)]
    public ?int $boxId = null;
    public string $boxSearch = '';

    /** @var array<int, string> item_id => code, for expected pieces that were scanned */
    public array $present = [];

    /** @var array<int, array{item_id: ?int, code: string}> */
    public array $extra = [];

    public ?array $feedback = null;
    public string $note = '';
    public ?int $viewAuditId = null;
    public bool $showView = false;

    public function start(int $id): void
    {
        $this->boxId = Box::findOrFail($id)->id;
        $this->reset(['present', 'extra', 'feedback', 'note']);
        $this->dispatch('scan-ready');
    }

    public function cancel(): void
    {
        $this->reset(['boxId', 'present', 'extra', 'feedback', 'note']);
    }

    // Pieces the system believes are in this box right now (in stock, in any of its packets).
    private function expected()
    {
        return $this->expectedInBox(Box::findOrFail($this->boxId))->orderBy('category')->get();
    }

    private function expectedInBox(Box $box)
    {
        return Item::whereIn('packet_id', $box->packets()->select('id'))->where('status', 'in_stock');
    }

    public function scan(string $raw): void
    {
        $raw = trim($raw);
        if (! $this->boxId || $raw === '') {
            return;
        }
        $this->dispatch('scan-ready');

        $item = StockLookup::item($raw);
        $expected = $this->expected()->keyBy('id');

        if ($item && $expected->has($item->id)) {
            if (isset($this->present[$item->id])) {
                $this->feedback = ['tone' => 'info', 'code' => $item->label, 'message' => 'Already scanned.'];

                return;
            }
            $this->present[$item->id] = $item->label;
            $this->feedback = ['tone' => 'success', 'code' => $item->label, 'message' => 'Present.'];

            return;
        }

        $code = $item?->label ?? strtoupper($raw);
        foreach ($this->extra as $e) {
            if ($e['code'] === $code) {
                $this->feedback = ['tone' => 'info', 'code' => $code, 'message' => 'Already marked extra.'];

                return;
            }
        }
        array_unshift($this->extra, ['item_id' => $item?->id, 'code' => $code]);
        $this->feedback = ['tone' => 'warning', 'code' => $code, 'message' => $item ? 'Extra: the system has it somewhere else.' : 'Extra: this code is not in the system.'];
    }

    public function unmarkExtra(string $code): void
    {
        $this->extra = array_values(array_filter($this->extra, fn ($entry) => $entry['code'] !== $code));
        $this->feedback = null;
        $this->dispatch('scan-ready');
    }

    public function unmarkPresent(int $itemId): void
    {
        unset($this->present[$itemId]);
        $this->feedback = null;
        $this->dispatch('scan-ready');
    }

    public function save()
    {
        if (! $this->boxId) {
            return;
        }
        $audit = DB::transaction(function () {
            $box = Box::lockForUpdate()->findOrFail($this->boxId);
            $expected = $this->expectedInBox($box)->get();
            $present = $expected->filter(fn ($item) => isset($this->present[$item->id]));
            $missing = $expected->reject(fn ($item) => isset($this->present[$item->id]));
            $audit = StockAudit::create([
                'box_id' => $this->boxId,
                'user_id' => Auth::id(),
                'expected_count' => $expected->count(),
                'present_count' => $present->count(),
                'missing_count' => $missing->count(),
                'extra_count' => count($this->extra),
                'note' => trim($this->note) ?: null,
            ]);
            $lines = [];
            foreach ($present as $item) {
                $lines[] = ['item_id' => $item->id, 'code' => $item->label, 'result' => 'present'];
            }
            foreach ($missing as $i) {
                $lines[] = ['item_id' => $i->id, 'code' => $i->label, 'result' => 'missing'];
            }
            foreach ($this->extra as $e) {
                $lines[] = ['item_id' => $e['item_id'], 'code' => $e['code'], 'result' => 'extra'];
            }
            $audit->lines()->createMany($lines);

            return $audit;
        });

        $this->cancel();
        $this->viewAuditId = $audit->id;
        $this->showView = true;
        $this->dispatch('toast', message: $audit->clean ? 'Audit saved: everything matched.' : 'Audit saved with ' . ($audit->missing_count + $audit->extra_count) . ' difference(s).', type: $audit->clean ? 'success' : 'warning');
    }

    public function view(int $id): void
    {
        $this->viewAuditId = $id;
        $this->showView = true;
    }

    public function reconcileMissing(int $lineId): void
    {
        abort_unless(Auth::user()?->can('stock.audit') && Auth::user()->can('movement.approve'), 403);

        $corrected = DB::transaction(function () use ($lineId) {
            $audit = StockAudit::findOrFail($this->viewAuditId);
            $box = Box::lockForUpdate()->findOrFail($audit->box_id);
            $line = $audit->lines()->where('result', 'missing')->lockForUpdate()->findOrFail($lineId);
            if ($box->audits()->where('id', '>', $audit->id)->exists() || $line->correction()->exists()) {
                return false;
            }

            $item = $this->expectedInBox($box)->where('updated_at', '<=', $audit->created_at)
                ->lockForUpdate()->find($line->item_id);
            if (! $item) {
                return false;
            }

            $line->correction()->create(['packet_id' => $item->packet_id, 'user_id' => Auth::id(), 'created_at' => now()]);
            $item->update(['packet_id' => null, 'status' => 'on_hold']);

            return true;
        });
        $this->dispatch('toast', message: $corrected ? 'Piece removed from the box and put on hold.' : 'The item or audit has changed. Check the latest audit.', type: $corrected ? 'success' : 'warning');
    }

    public function render()
    {
        $expected = $this->boxId ? $this->expected() : collect();
        $viewing = $this->viewAuditId ? StockAudit::with(['box:id,code', 'user:id,name', 'lines.correction'])->find($this->viewAuditId) : null;
        $canReconcile = $viewing?->box && Auth::user()?->can('movement.approve')
            && ! $viewing->box->audits()->where('id', '>', $viewing->id)->exists();

        return view('livewire.stock.stock-audit', [
            'box' => $this->boxId ? Box::find($this->boxId) : null,
            'expected' => $expected,
            'scanned' => $expected->filter(fn ($item) => isset($this->present[$item->id])),
            'missing' => $expected->reject(fn ($i) => isset($this->present[$i->id])),
            'boxes' => $this->boxId ? collect() : Box::withMax('audits', 'created_at')
                ->when(trim($this->boxSearch) !== '', fn ($query) => $query->where('code', 'like', '%' . trim($this->boxSearch) . '%'))
                ->orderBy('code')->get(),
            'history' => StockAudit::with(['box:id,code', 'user:id,name'])->latest('id')->limit(15)->get(),
            'viewing' => $viewing,
            'currentExpected' => $viewing?->box ? $this->expectedInBox($viewing->box)->count() : null,
            'reconcilableItems' => $canReconcile ? $this->expectedInBox($viewing->box)
                ->where('updated_at', '<=', $viewing->created_at)->pluck('id')->all() : [],
        ])->layout('components.layouts.app', ['title' => 'Stock audit · Radharani Jewellery ERP']);
    }
}
