<?php

namespace Tests\Feature\Movement;

use App\Livewire\Sales\InvoiceView;
use App\Livewire\Sales\SaleVerificationQueue;
use App\Livewire\Stock\StockAuditPage;
use App\Models\Customer\Customer;
use App\Models\Sales\Sale;
use App\Models\Stock\Box;
use App\Models\Stock\Item;
use App\Models\Stock\StockAudit;
use App\Models\User;
use App\Services\AdvanceService;
use App\Services\CashBook;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Livewire\Livewire;
use Tests\TestCase;

class AuditAndReturnsTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        if (config('database.default') !== 'mysql') {
            $this->markTestSkipped('Requires a migrated MySQL test database.');
        }

        $this->actingAs(User::role('owner')->firstOrFail());
    }

    private function piece(int $packetId): Item
    {
        return Item::create([
            'packet_id' => $packetId, 'internal_code' => Item::generateInternalCode(),
            'metal' => 'silver', 'purity' => '92.5', 'category' => 'Ring', 'weight' => 5, 'making_value' => 0, 'status' => 'in_stock',
        ]);
    }

    public function test_box_search_scan_removal_and_missing_stock_correction(): void
    {
        $box = Box::create(['code' => 'AUDIT-BOX-123']);
        $other = Box::create(['code' => 'UNRELATED-BOX']);
        $packet = $box->packets()->create(['code' => 'AUDIT-PACKET']);
        $present = $this->piece($packet->id);
        $missing = $this->piece($packet->id);

        $audit = Livewire::test(StockAuditPage::class)
            ->set('boxSearch', 'BOX-123')->assertSee($box->code)->assertDontSee($other->code)
            ->call('start', $box->id)->call('scan', $present->label)->call('scan', 'UNRECOGNIZED')
            ->assertSet('extra.0.code', 'UNRECOGNIZED')->call('unmarkExtra', 'UNRECOGNIZED')->assertSet('extra', [])
            ->call('unmarkPresent', $present->id)->assertSet('present', [])
            ->call('scan', $present->label)->call('save')->assertHasNoErrors();

        $saved = StockAudit::where('box_id', $box->id)->sole();
        $this->assertEquals([2, 1, 1, 0], [$saved->expected_count, $saved->present_count, $saved->missing_count, $saved->extra_count]);
        $missingLine = $saved->lines()->where('result', 'missing')->sole();
        $audit->call('reconcileMissing', $missingLine->id)->assertSee('Current expected stock: 1');
        $this->assertSame('on_hold', $missing->fresh()->status);
        $this->assertNull($missing->fresh()->packet_id);
        $this->assertEquals(2, $saved->fresh()->expected_count);
    }

    public function test_sale_without_tally_number_accepts_partial_credit_and_cash_refund(): void
    {
        $packetId = $this->packetId();
        $first = $this->piece($packetId);
        $second = $this->piece($packetId);
        foreach ([$first, $second] as $item) {
            $item->update(['status' => 'reserved']);
        }
        $customer = Customer::create(['name' => 'Return Customer', 'phone' => '9876543219']);
        $sale = Sale::create([
            'customer_id' => $customer->id, 'type' => 'sale', 'invoice_number' => 'TEST-INTERNAL-REF',
            'total' => 100, 'created_by' => auth()->id(),
        ]);
        $sale->items()->attach([$first->id => ['price_at_sale' => 60], $second->id => ['price_at_sale' => 40]]);
        $sale->payments()->create(['mode' => 'cash', 'amount' => 80, 'user_id' => auth()->id()]);

        Livewire::test(SaleVerificationQueue::class)->call('startVerify', $sale->id)
            ->call('verify')->assertHasErrors('tallyNumber')
            ->set('withoutTallyNumber', true)->call('verify')->assertHasNoErrors();
        $this->assertTrue((bool) $sale->fresh()->confirmed_by_accountant);
        $this->assertNull($sale->fresh()->tally_number);
        $this->assertSame('sold', $first->fresh()->status);

        $bill = Livewire::test(InvoiceView::class, ['sale' => $sale->fresh()])->assertSee('Unassigned')
            ->call('startReturn')->set('returnPacket', $packetId)->set('returnItems', [$first->id])
            ->set('returnReason', 'First piece returned')->call('recordReturn')->assertHasNoErrors();
        $this->assertSame('in_stock', $first->fresh()->status);
        $this->assertSame('sold', $second->fresh()->status);
        $this->assertEquals(40, app(AdvanceService::class)->balance($customer->id));
        $this->assertEquals(0, $sale->fresh()->balance);

        $cash = app(CashBook::class);
        $before = $cash->balance('main', CashBook::today());
        $bill->call('startReturn')->set('returnPacket', $packetId)->set('returnItems', [$second->id])
            ->set('returnSettlement', 'cash')->set('returnReason', 'Second piece returned')
            ->call('recordReturn')->assertHasNoErrors()->assertDontSee('Return items');
        $this->assertEquals($before - 40, $cash->balance('main', CashBook::today()));
        $this->assertEquals(100, $sale->fresh()->returned_amount);
        $this->assertEquals(0, $sale->fresh()->balance);

        $bill->call('startReturn')->set('returnPacket', $packetId)->set('returnItems', [$second->id])
            ->set('returnReason', 'Duplicate return')->call('recordReturn')->assertHasErrors('returnItems');
        $this->assertEquals(2, $sale->returns()->count());
    }
}
