<?php

namespace Tests\Feature\Portal2027;

use App\Enums\UserRole;
use App\Models\FxRate;
use App\Models\Invoice;
use App\Models\OutboxMessage;
use App\Models\WriterInvoice;
use App\Services\Money\FxService;
use App\Services\Money\InvoiceService;
use App\Services\Web\PageUnavailable;
use App\Services\Web\PublicPage;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class MoneyTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
    }

    private function invoice(array $data = [])
    {
        return $this->postJson($this->url('money/invoices'), ['client_id' => $this->account->id, 'issue_date' => '2026-03-02', 'currency' => 'AUD', 'gst' => true, 'lines' => [['description' => 'Articles', 'quantity' => 3, 'unit_price' => 33.33], ['description' => 'Edit', 'quantity' => 0.5, 'unit_price' => 10.01]], ...$data]);
    }

    public function test_totals_gst_and_due_date_and_issuing_needs_payment_approval(): void
    {
        $id = $this->as('admin')->getJson($this->url('money/invoices'))->assertOk() ? $this->invoice()->assertOk()->assertJsonPath('data.subtotal', '105.00')->assertJsonPath('data.gst_amount', '10.50')->assertJsonPath('data.total', '115.50')->assertJsonPath('data.due_date', '2026-03-09')->json('data.id') : null;
        $this->postJson($this->url("money/invoices/$id/issue"))->assertForbidden();
        $this->permit('admin', 'money.payments.approve');
        $this->postJson($this->url("money/invoices/$id/issue"))->assertOk();
        $this->putJson($this->url("money/invoices/$id"), ['client_id' => $this->account->id, 'issue_date' => '2026-03-02', 'currency' => 'AUD', 'gst' => false, 'lines' => [['description' => 'x', 'quantity' => 1, 'unit_price' => 1]]])->assertUnprocessable();
        $this->postJson($this->url("money/invoices/$id/paid"), ['paid_at' => '2026-03-05'])->assertOk()->assertJsonPath('data.status', 'paid');
        $this->postJson($this->url("money/invoices/$id/void"))->assertUnprocessable();
        $this->invoice(['client_id' => $this->foreign->id])->assertNotFound();
    }

    public function test_the_exchange_rate_of_the_issue_week_is_fixed_on_the_invoice(): void
    {
        $id = $this->as('owner')->invoice(['currency' => 'USD', 'gst' => false, 'lines' => [['description' => 'x', 'quantity' => 1, 'unit_price' => 100]]])->assertOk()->json('data.id');
        $this->postJson($this->url("money/invoices/$id/issue"))->assertUnprocessable()->assertJsonValidationErrors('currency');
        $rate = fn (float $value) => $this->postJson('/admin/api/operations/rates', ['currency' => 'USD', 'date' => '2026-03-04', 'rate' => $value])->assertOk();
        $rate(1.5);
        $this->postJson($this->url("money/invoices/$id/issue"))->assertOk()->assertJsonPath('data.total_aud', 150);
        $rate(2.0);
        $this->assertSame('1.500000', Invoice::query()->findOrFail($id)->rate_to_aud);
        $this->assertSame(1, FxRate::query()->count());
        $this->as('admin')->postJson('/admin/api/operations/rates', ['currency' => 'USD', 'date' => '2026-03-04', 'rate' => 3])->assertForbidden();
    }

    public function test_missing_weekly_rates_are_read_from_the_central_bank_and_entered_ones_stay(): void
    {
        $this->travelTo('2026-03-04 03:00:00');
        $this->as('owner')->postJson('/admin/api/operations/rates', ['currency' => 'USD', 'date' => '2026-03-02', 'rate' => 1.5])->assertOk();
        auth()->logout();
        $this->app->bind(PublicPage::class, fn () => new PublicPage(fn () => ['93.184.216.34']));
        Http::fake(['www.ecb.europa.eu/*' => Http::sequence()
            ->push("<Cube time='2026-03-03'><Cube currency='USD' rate='1.0800'/><Cube currency='GBP' rate='0.8500'/></Cube>")
            ->push("<Cube time='2026-03-03'><Cube currency='USD' rate='1.0800'/><Cube currency='GBP' rate='0.8500'/><Cube currency='AUD' rate='1.7000'/></Cube>")]);
        $pull = fn () => DatabaseContext::forPlatform(fn () => app(FxService::class)->pullWeek());
        try {
            $pull();
            $this->fail('An answer without AUD was used.');
        } catch (PageUnavailable) {
            $this->assertSame(1, FxRate::query()->count());
        }
        $this->assertSame([2, 0], [$pull(), $pull()]);
        Http::assertSentCount(2);
        $this->assertSame(['EUR' => ['1.700000', 'ecb'], 'GBP' => ['2.000000', 'ecb'], 'USD' => ['1.500000', 'manual']], FxRate::query()->whereDate('week_start', '2026-03-02')->orderBy('currency')->get()->mapWithKeys(fn ($rate) => [$rate->currency => [$rate->rate_to_aud, $rate->source]])->all());
    }

    public function test_reminders_are_drafted_once_per_step_and_never_sent(): void
    {
        $id = $this->as('owner')->invoice()->json('data.id');
        $this->postJson($this->url("money/invoices/$id/issue"))->assertOk();
        $service = app(InvoiceService::class);
        $counts = [];
        foreach (['2026-03-15', '2026-03-16', '2026-03-17', '2026-03-23', '2026-03-30', '2026-05-01'] as $day) {
            $this->travelTo("$day 03:00:00");
            $counts[$day] = $service->draftReminders($this->space);
        }
        $this->assertSame(['2026-03-15' => 0, '2026-03-16' => 1, '2026-03-17' => 0, '2026-03-23' => 1, '2026-03-30' => 1, '2026-05-01' => 0], $counts);
        // A later step replaces one that never left, so the client does not get two at once.
        $this->assertSame([[7, 'cancelled'], [14, 'cancelled'], [21, 'waiting']], OutboxMessage::query()->orderBy('id')->get()->map(fn ($row) => [$row->reminder_step, $row->status->value])->all());
    }

    public function test_writer_pay_is_capped_and_a_difference_is_never_approved_silently(): void
    {
        Storage::fake('local');
        $this->travelTo('2026-03-20 03:00:00');
        $this->piece(['stage' => 'published', 'word_count' => 15, 'client_approved_at' => '2026-03-10 00:00:00']);
        $this->piece(['stage' => 'approved', 'word_count' => 8, 'client_approved_at' => '2026-03-11 00:00:00']);
        $this->piece(['stage' => 'client_review', 'word_count' => 9]);
        $this->as('writer')->getJson($this->url('money/own-pay?month=2026-03'))->assertOk()->assertJsonPath('data.total', 1.8)->assertJsonCount(2, 'data.lines');
        $upload = fn (float $amount) => $this->as('writer')->post($this->url('money/own-pay'), ['month' => '2026-03', 'amount' => $amount, 'file' => UploadedFile::fake()->create('invoice.pdf', 20, 'application/pdf')], ['Accept' => 'application/json']);
        $upload(50)->assertOk()->assertJsonPath('data.invoice.status', 'check')->assertJsonPath('data.invoice.difference', 48.2);
        $invoice = WriterInvoice::query()->sole();
        $url = $this->url("money/writer-invoices/$invoice->id");
        $this->postJson("$url/approve")->assertForbidden();
        $this->as('admin')->postJson("$url/approve", ['note' => 'ok'])->assertForbidden();
        $this->permit('admin', 'money.payments.approve');
        $this->postJson("$url/approve")->assertUnprocessable()->assertJsonValidationErrors('note');
        $this->postJson("$url/query", ['note' => 'Too high'])->assertOk();
        $upload(1.80)->assertOk()->assertJsonPath('data.invoice.status', 'matched');
        $this->as('admin')->postJson("$url/approve")->assertOk();
        $upload(2)->assertUnprocessable();
        $this->assertSame(['uploaded', 'queried', 'replaced', 'approved'], $invoice->events()->orderBy('id')->pluck('action')->all());

        $this->as('writer')->get("$url/download")->assertOk();
        $colleague = $this->member($this->space, UserRole::Writer);
        $this->actingAs($colleague)->get("$url/download")->assertNotFound();
        foreach (['team_leader', 'va'] as $role) {
            $this->as($role)->get("$url/download")->assertNotFound();
        }
        foreach (['sales', 'client'] as $role) {
            $this->assertContains($this->as($role)->get("$url/download")->status(), [403, 404]);
        }
        $this->as('writer')->post($this->url('money/own-pay'), ['month' => '2026-04', 'amount' => 1, 'file' => UploadedFile::fake()->create('x.html', 5, 'text/html')], ['Accept' => 'application/json'])->assertUnprocessable();
    }

    public function test_revenue_groups_issued_invoices_by_month_and_client(): void
    {
        $save = ['client_id' => $this->account->id, 'issue_date' => '2026-03-10', 'currency' => 'AUD', 'gst' => true, 'lines' => [['description' => 'Retainer', 'quantity' => 2, 'unit_price' => 500]]];
        $id = $this->as('owner')->postJson($this->url('money/invoices'), $save)->assertSuccessful()->json('data.id');
        $this->postJson($this->url('money/invoices'), $save)->assertSuccessful();
        $this->postJson($this->url("money/invoices/$id/issue"))->assertOk();
        $this->getJson($this->url('money/revenue?year=2026'))->assertOk()
            ->assertJsonPath('data.total', 1000)->assertJsonPath('data.months.2.total', 1000)
            ->assertJsonPath('data.top_clients', [['name' => $this->account->name, 'total' => 1000]]);
        $this->as('writer')->getJson($this->url('money/revenue?year=2026'))->assertForbidden();
    }
}
