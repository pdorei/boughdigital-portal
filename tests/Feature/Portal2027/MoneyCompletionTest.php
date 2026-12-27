<?php

namespace Tests\Feature\Portal2027;

use App\Enums\PlatformIntegrationProvider;
use App\Jobs\Connectors\ReadXeroLedger;
use App\Jobs\Money\DraftMonthlyInvoices;
use App\Models\FxRate;
use App\Models\Invoice;
use App\Models\PlatformIntegration;
use App\Models\WriterInvoice;
use App\Models\XeroRecord;
use App\Services\Money\FxService;
use App\Services\Platform\PortalDefaults;
use App\Support\Tenancy\DatabaseContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class MoneyCompletionTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        Http::preventStrayRequests();
    }

    private function terms(array $terms = []): void
    {
        $this->account->commercial()->updateOrCreate([], ['workspace_id' => $this->space->id, 'billing_model' => 'retainer', 'currency' => 'AUD', 'retainer_fee' => 2000, 'margin_percent' => 35, ...$terms]);
    }

    private function draft(array $data = [])
    {
        return $this->postJson($this->url('money/invoices'), ['client_id' => $this->account->id, 'issue_date' => '2026-03-02', 'currency' => 'AUD', 'gst' => false, 'lines' => [['description' => 'Articles (March)', 'quantity' => 1, 'unit_price' => 1000]], ...$data]);
    }

    private function xero(array $rows): void
    {
        PlatformIntegration::query()->updateOrCreate(['provider' => PlatformIntegrationProvider::Xero], ['status' => 'connected', 'connected_at' => now()->subDay(),
            'credentials' => ['client_secret' => 's', 'access_token' => 't', 'refresh_token' => 'r', 'expires_at' => now()->addDay()->getTimestamp()], 'settings' => ['client_id' => 'app', 'workspace_id' => $this->space->id, 'tenant_id' => 'tenant-1']]);
        Http::fake(['https://api.xero.com/*' => fn ($request) => $request->method() === 'GET' ? Http::response(str_contains($request->url(), 'Organisation') ? ['Organisations' => [['BaseCurrency' => 'AUD']]] : ['Invoices' => $rows]) : Http::response([], 500)]);
    }

    public function test_an_invoice_is_a_real_pdf_with_the_details_it_was_issued_with(): void
    {
        $details = ['business_name' => 'Test Agency', 'business_number' => 'Number 1', 'address' => '1 Test Street', 'bank_details' => 'Account 111', 'payment_note' => 'Thank you'];
        $this->as('admin')->putJson($this->url('money/invoice-details'), $details)->assertForbidden();
        $this->as('team_leader')->getJson($this->url('money/invoice-details'))->assertForbidden();
        $this->as('owner')->putJson($this->url('money/invoice-details'), $details)->assertOk()->assertJsonPath('data.bank_details', 'Account 111');
        $this->assertStringNotContainsString('Account 111', DB::table('activity_log')->get()->toJson());
        $this->as('admin')->getJson($this->url('money/invoice-details'))->assertOk()->assertJsonPath('data.can_change', false);

        $id = $this->as('owner')->draft(['bill_to' => '2 Client Road'])->assertOk()->json('data.id');
        $this->postJson($this->url("money/invoices/$id/issue"))->assertOk();
        $this->putJson($this->url('money/invoice-details'), [...$details, 'bank_details' => 'Account 222'])->assertOk();
        $pdf = $this->get($this->url("money/invoices/$id/pdf"))->assertOk()->assertHeader('Content-Type', 'application/pdf')->getContent();
        $this->assertStringStartsWith('%PDF-1.4', $pdf);
        $this->assertStringEndsWith('%%EOF', rtrim($pdf));
        // Every object is where the cross reference table says it is.
        preg_match('/startxref\n(\d+)/', $pdf, $start);
        $this->assertSame('xref', substr($pdf, (int) $start[1], 4));
        preg_match_all('/^(\d{10}) 00000 n/m', $pdf, $offsets);
        foreach ($offsets[1] as $index => $offset) {
            $this->assertStringStartsWith(($index + 1).' 0 obj', substr($pdf, (int) $offset, 12));
        }
        $page = $this->get($this->url("money/invoices/$id/document"))->assertOk()->getContent();
        foreach (['Test Agency', '1 Test Street', '2 Client Road', 'Account 111', 'Thank you'] as $text) {
            $this->assertStringContainsString($text, $page);
        }
        $this->assertStringNotContainsString('Account 222', $page);
        foreach (['team_leader', 'writer', 'client', 'sales', 'va'] as $role) {
            $this->as($role)->get($this->url("money/invoices/$id/pdf"))->assertForbidden();
        }
        // The address is offered again for the next invoice.
        $this->assertSame('2 Client Road', collect($this->as('owner')->getJson($this->url('money/invoices'))->json('clients'))->firstWhere('value', $this->account->id)['bill_to']);
    }

    public function test_an_invoice_uses_the_agreed_currency_and_a_draft_shows_an_estimate(): void
    {
        $this->terms(['currency' => 'USD']);
        FxRate::query()->create(['week_start' => '2026-03-02', 'currency' => 'USD', 'rate_to_aud' => 1.5, 'source' => 'manual']);
        $this->as('owner')->draft()->assertUnprocessable()->assertJsonValidationErrors('currency');
        $this->draft(['currency' => 'USD'])->assertOk()->assertJsonPath('data.total_aud', 1500)->assertJsonPath('data.rate_fixed', false);
        $this->assertNull(Invoice::query()->sole()->rate_to_aud);
    }

    public function test_monthly_drafts_are_prepared_once_and_never_issued_or_sent(): void
    {
        $this->terms();
        $this->travelTo('2026-03-10 02:00:00');
        DraftMonthlyInvoices::dispatchSync($this->space->id);
        $this->assertDatabaseCount('invoices', 0);
        $this->travelTo('2026-03-26 02:00:00');
        DraftMonthlyInvoices::dispatchSync($this->space->id);
        DraftMonthlyInvoices::dispatchSync($this->space->id);
        $invoice = Invoice::query()->sole();
        $this->assertSame(['draft', '2026-04-01', '2000.00'], [$invoice->status->value, $invoice->issue_date->toDateString(), $invoice->subtotal]);
        $this->assertDatabaseCount('outbox_messages', 0);
        $this->assertDatabaseHas('user_notifications', ['user_id' => $this->people['admin']->id, 'event' => 'invoice.drafts']);
        // A person decided against it, so it is not made again.
        $invoice->update(['status' => 'void']);
        DraftMonthlyInvoices::dispatchSync($this->space->id);
        $this->assertDatabaseCount('invoices', 1);
        Http::assertNothingSent();
    }

    public function test_income_and_bills_from_xero_count_once_and_only_in_their_workspace(): void
    {
        $this->travelTo('2026-03-20 02:00:00');
        $id = $this->as('owner')->draft()->json('data.id');
        $this->postJson($this->url("money/invoices/$id/issue"))->assertOk();
        $number = Invoice::query()->sole()->number;
        $row = fn (string $id, string $type, string $number, string $contact, float $amount, array $more = []) => ['InvoiceID' => $id, 'Type' => $type, 'InvoiceNumber' => $number, 'Contact' => ['Name' => $contact], 'Date' => '/Date(1773100800000+0000)/', 'SubTotal' => $amount, 'CurrencyCode' => 'AUD', 'Status' => 'AUTHORISED', ...$more];
        $this->xero([$row('a', 'ACCREC', $number, 'Acorn Legal', 1000), $row('b', 'ACCREC', 'OLD-9', 'Direct Client', 300), $row('c', 'ACCREC', 'OLD-10', 'Direct Client', 100, ['CurrencyCode' => 'USD', 'CurrencyRate' => 0.5]), $row('d', 'ACCPAY', 'B-1', 'Tool Shop', 80), $row('e', 'ACCPAY', 'B-2', 'QA Writer', 500)]);
        ReadXeroLedger::dispatchSync($this->space->id);
        $this->assertSame(['a' => true, 'b' => false, 'c' => false, 'd' => false, 'e' => true], XeroRecord::query()->orderBy('xero_id')->pluck('in_portal', 'xero_id')->all());

        $this->as('owner')->getJson($this->url('money/revenue?year=2026'))->assertOk()->assertJsonPath('data.total', 1500)->assertJsonPath('data.from_xero', 500);
        $bill = collect($this->getJson($this->url('money/costs?year=2026'))->assertOk()->json('data'))->sole();
        $this->assertSame(['xero', 'Tool Shop, B-1', '80.00'], [$bill['category'], $bill['description'], $bill['amount_aud']]);
        $finance = $this->getJson($this->url('reporting/agency'))->assertOk()->json('data.finance');
        $this->assertSame([1500, 80], [(int) $finance['months'][2]['income'], (int) $finance['months'][2]['costs']]);
        $this->assertSame(1420, (int) $finance['margin']['amount']);
        $this->getJson('/elsewhere/api/money/revenue?year=2026')->assertOk()->assertJsonPath('data.total', 0);
        // Only read, nothing was written there.
        Http::assertNotSent(fn ($request) => $request->method() !== 'GET');
        foreach (['team_leader', 'client'] as $role) {
            $this->as($role)->getJson($this->url('money/costs'))->assertForbidden();
        }
        $this->assertArrayNotHasKey('finance', array_filter($this->as('team_leader')->getJson($this->url('reporting/agency'))->json('data') ?? []));
    }

    public function test_the_rate_of_the_week_comes_from_xero_and_an_entered_one_stays(): void
    {
        $this->travelTo('2026-03-04 03:00:00');
        FxRate::query()->create(['week_start' => '2026-03-02', 'currency' => 'EUR', 'rate_to_aud' => 1.7, 'source' => 'manual']);
        $this->xero([['InvoiceID' => 'x', 'CurrencyCode' => 'USD', 'CurrencyRate' => 0.625], ['InvoiceID' => 'y', 'CurrencyCode' => 'EUR', 'CurrencyRate' => 0.5]]);
        $this->assertSame(1, DatabaseContext::forPlatform(fn () => app(FxService::class)->pullWeek(false)));
        $this->assertSame(['EUR' => '1.700000', 'USD' => '1.600000'], FxRate::query()->orderBy('currency')->pluck('rate_to_aud', 'currency')->all());
    }

    public function test_checks_name_double_numbers_double_retainers_and_missing_details(): void
    {
        $this->terms();
        $this->travelTo('2026-03-20 02:00:00');
        $this->as('owner')->draft()->assertOk();
        $this->draft(['issue_date' => '2026-03-09'])->assertOk();
        XeroRecord::query()->create(['workspace_id' => $this->space->id, 'xero_id' => 'z', 'kind' => 'income', 'number' => Invoice::query()->orderBy('id')->first()->number, 'contact' => 'Somebody Else', 'date' => '2026-03-01', 'currency' => 'AUD', 'subtotal' => 5, 'amount_aud' => 5, 'in_portal' => true]);
        $text = collect($this->getJson($this->url('money/invoice-checks'))->assertOk()->json('data'))->where('ok', false)->pluck('text')->implode(' ');
        foreach (['Somebody Else', 'has 2 invoices in March 2026', 'bank details'] as $part) {
            $this->assertStringContainsString($part, $text);
        }
        $this->as('team_leader')->getJson($this->url('money/invoice-checks'))->assertForbidden();
    }

    public function test_ai_costs_are_in_aud_and_say_when_there_is_no_rate(): void
    {
        $this->travelTo('2026-03-04 03:00:00');
        DB::table('ai_runs')->insert(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'purpose' => 'triage', 'model' => 'm', 'input_tokens' => 10, 'output_tokens' => 5, 'cost_usd' => 2, 'status' => 'done', 'created_at' => now(), 'updated_at' => now()]);
        $this->as('owner')->getJson($this->url('reporting/ai-costs'))->assertOk()->assertJsonPath('data.0.cost_aud', null)->assertJsonPath('data.0.cost_usd', 2);
        FxRate::query()->create(['week_start' => '2026-03-02', 'currency' => 'USD', 'rate_to_aud' => 1.5, 'source' => 'manual']);
        $this->getJson($this->url('reporting/ai-costs'))->assertOk()->assertJsonPath('data.0.cost_aud', 3);
    }

    public function test_matching_writer_invoices_are_approved_together_and_others_wait(): void
    {
        Storage::fake('local');
        $this->travelTo('2026-03-20 02:00:00');
        $this->piece(['stage' => 'published', 'client_approved_at' => now()->subDay(), 'word_count' => 1000, 'word_target' => 1000]);
        $upload = fn (float $amount) => $this->as('writer')->post($this->url('money/own-pay?month=2026-03'), ['amount' => $amount, 'file' => UploadedFile::fake()->create('i.pdf', 5, 'application/pdf')], ['Accept' => 'application/json'])->assertSuccessful();
        $upload(90);
        $url = $this->url('money/writer-invoices/approve-matched?month=2026-03');
        $this->as('admin')->postJson($url)->assertForbidden();
        $this->as('owner')->postJson($url)->assertOk()->assertJsonPath('data.approved', 0);
        $upload(100);
        $this->as('owner')->postJson($url)->assertOk()->assertJsonPath('data.approved', 1);
        $this->assertSame('approved', WriterInvoice::query()->sole()->status->value);
        $this->getJson($this->url('money/writer-invoices?month=2026-03'))->assertOk()->assertJsonPath('pay_run', null);
        $this->assertSame(0, PortalDefaults::get('pay_run_day'));
    }
}
