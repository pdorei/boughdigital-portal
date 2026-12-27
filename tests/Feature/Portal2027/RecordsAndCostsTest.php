<?php

namespace Tests\Feature\Portal2027;

use App\Models\ClientMetric;
use App\Models\CostEntry;
use App\Models\Invoice;
use App\Models\Policy;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\Concerns\CreatesPortalFixtures;
use Tests\TestCase;

class RecordsAndCostsTest extends TestCase
{
    use CreatesPortalFixtures, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpPortal();
        $this->travelTo('2027-03-10 02:00:00');
    }

    public function test_a_policy_can_be_a_file_and_a_new_file_is_a_new_version(): void
    {
        $url = $this->url('people/policies');
        $data = ['title' => 'Leave', 'type' => 'policy', 'audience' => ['writer']];
        $this->as('owner')->postJson($url, $data)->assertUnprocessable();
        $this->post($url, [...$data, 'file' => UploadedFile::fake()->create('evil.php', 5)], ['Accept' => 'application/json'])->assertUnprocessable();
        $this->post($url, [...$data, 'file' => UploadedFile::fake()->create('leave.pdf', 5, 'application/pdf')], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.0.file.name', 'leave.pdf');
        $policy = Policy::query()->sole();
        $first = $policy->storage_path;
        $this->assertStringStartsWith("workspaces/{$this->space->id}/policies/", $first);

        $file = $this->url("people/policies/$policy->id/file");
        $this->as('writer')->get($file)->assertOk()->assertDownload('leave.pdf');
        $this->as('va')->getJson($file)->assertNotFound();
        $this->as('client')->getJson($file)->assertNoAccess();
        $this->as('writer')->postJson("$url/$policy->id/confirm", ['version' => 1])->assertOk()->assertJsonPath('data.0.read', true);

        // Only another name: everyone's confirmation still counts.
        $this->as('owner')->putJson("$url/$policy->id", [...$data, 'title' => 'Leave days'])->assertOk()->assertJsonPath('data.0.version', 1)->assertJsonPath('data.0.read_count', 1);
        $this->post("$url/$policy->id", [...$data, '_method' => 'PUT', 'file' => UploadedFile::fake()->create('leave2.pdf', 5, 'application/pdf')], ['Accept' => 'application/json'])->assertOk()->assertJsonPath('data.0.version', 2)->assertJsonPath('data.0.read_count', 0);
        $this->assertSame([$first, $policy->refresh()->storage_path], $policy->versions()->orderBy('version')->pluck('storage_path')->all());
        Storage::disk($policy->storage_disk)->assertExists($first);
        Storage::disk($policy->storage_disk)->deleteDirectory("workspaces/{$this->space->id}/policies");
    }

    public function test_costs_count_in_the_overview_and_only_the_right_people_change_them(): void
    {
        $url = $this->url('money/costs');
        $cost = ['month' => '2027-02', 'category' => 'tools', 'description' => 'Semrush plan', 'amount_aud' => 210.5];
        foreach (['team_leader', 'writer', 'va', 'sales', 'client'] as $role) {
            $this->as($role)->postJson($url, $cost)->assertNoAccess();
            $this->as($role)->getJson($url)->assertNoAccess();
        }
        $this->as('admin')->postJson($url, [...$cost, 'amount_aud' => 0])->assertUnprocessable();
        $this->postJson($url, $cost)->assertOk();
        $this->assertEquals(210.5, $this->getJson($this->url('reporting/agency'))->assertOk()->json('data.finance.months.1.costs'));
        $entry = CostEntry::query()->sole();
        $this->putJson("$url/$entry->id", [...$cost, 'month' => '2027-01'])->assertOk();
        $this->assertSame('2027-01', $this->getJson("$url?year=2027")->json('data.0.month'));
        $foreign = CostEntry::query()->create(['workspace_id' => $this->other->id, 'month' => '2027-01-01', 'category' => 'team', 'description' => 'x', 'amount_aud' => 5]);
        $this->deleteJson("$url/$foreign->id")->assertNotFound();
        $this->deleteJson("$url/$entry->id")->assertOk();
        $this->assertSame([$foreign->id], CostEntry::query()->pluck('id')->all());
    }

    public function test_pieces_are_drafted_on_one_invoice_only(): void
    {
        $this->account->commercial()->create(['workspace_id' => $this->space->id, 'billing_model' => 'pay_per_piece', 'currency' => 'AUD', 'word_price' => 0.15, 'margin_percent' => 35]);
        $done = $this->piece(['stage' => 'approved', 'client_approved_at' => '2027-03-02 00:00:00', 'word_count' => 1001]);
        $this->piece(['title' => 'Too old', 'stage' => 'approved', 'client_approved_at' => '2027-01-20 00:00:00', 'word_count' => 500]);
        $this->piece(['title' => 'Not approved', 'word_count' => 500]);
        $this->as('admin')->postJson($this->url('money/invoice-drafts'))->assertOk()->assertJsonPath('data.created', 1);
        $invoice = Invoice::query()->with('lines')->sole();
        $this->assertSame([$done->id, '150.15', '2027-04-01'], [$invoice->lines->sole()->article_id, $invoice->lines->sole()->amount, $invoice->issue_date->toDateString()]);

        // Editing the draft keeps the link, and next month the piece is not charged again.
        $line = $this->getJson($this->url('money/invoices'))->json('data.0.lines.0');
        $edit = ['client_id' => $this->account->id, 'issue_date' => '2027-04-01', 'currency' => 'AUD', 'gst' => true, 'lines' => [[...$line, 'description' => 'Changed']]];
        $this->putJson($this->url("money/invoices/$invoice->id"), $edit)->assertOk();
        $this->assertSame($done->id, $invoice->lines()->sole()->article_id);
        $this->putJson($this->url("money/invoices/$invoice->id"), [...$edit, 'lines' => [$edit['lines'][0], $edit['lines'][0]]])->assertUnprocessable();
        $this->travelTo('2027-04-10 02:00:00');
        $this->postJson($this->url('money/invoice-drafts'))->assertOk()->assertJsonPath('data.created', 0);
        $invoice->update(['status' => 'void']);
        $this->postJson($this->url('money/invoice-drafts'))->assertOk()->assertJsonPath('data.created', 1);
        $this->getJson($this->url('money/rates'))->assertOk();
        $this->as('writer')->getJson($this->url('money/rates'))->assertNoAccess();
    }

    public function test_links_and_ids_of_other_services_are_shown_and_secrets_are_not(): void
    {
        $url = $this->url("clients/{$this->account->id}/integrations");
        $this->as('admin')->postJson($url, ['provider' => 'wordpress', 'credentials' => ['reference' => 'javascript:alert(1)']])->assertUnprocessable();
        $this->postJson($url, ['provider' => 'wordpress', 'credentials' => ['reference' => 'https://acorn.example/wp-admin', 'app_password' => 'top-secret']])->assertCreated()->assertDontSee('top-secret');
        $this->postJson($url, ['provider' => 'semrush', 'credentials' => ['reference' => 'pasted-secret']])->assertUnprocessable();
        $this->postJson($url, ['provider' => 'semrush', 'credentials' => ['reference' => '7654321']])->assertCreated();
        $rows = $this->as('team_leader')->getJson($url)->assertOk()->assertDontSee('top-secret')->json('data');
        $this->assertSame(['semrush' => '7654321', 'wordpress' => 'https://acorn.example/wp-admin'], array_column($rows, 'reference', 'provider'));
        $this->postJson($url, ['provider' => 'xero', 'credentials' => ['reference' => 'Acorn']])->assertNoAccess();
    }

    public function test_the_calendar_and_content_types_have_their_own_pages(): void
    {
        foreach (['team_leader' => 200, 'admin' => 200, 'sales' => 403, 'client' => 403] as $role => $status) {
            $this->as($role)->get('/bough/calendar')->assertStatus($status);
            $this->as($role)->get('/bough/content-types')->assertStatus($status);
        }
        $this->as('team_leader')->getJson($this->url("delivery/clients/{$this->account->id}/calendar"))->assertOk()->assertJsonPath('data.slug', 'acorn-legal');
        $this->getJson($this->url('delivery/content-types'))->assertOk();
        $this->getJson($this->url("delivery/clients/{$this->foreign->id}/calendar"))->assertNotFound();
    }

    public function test_the_return_on_content_is_worked_out_and_stays_with_people_who_see_prices(): void
    {
        $url = $this->url("reporting/clients/{$this->account->id}/performance");
        // A client without terms or invoices is the usual case at the start.
        $this->account->commercial()->delete();
        $this->assertEquals(['AUD', 0, null], array_values(array_intersect_key($this->as('admin')->getJson($url)->assertOk()->json('data.content_return'), ['currency' => 1, 'cost' => 1, 'returned' => 1])));
        $terms = ['workspace_id' => $this->space->id, 'billing_model' => 'retainer', 'currency' => 'AUD', 'enquiry_value' => null];
        $this->account->commercial()->updateOrCreate([], $terms);
        $number = 0;
        foreach ([['2026-01-10', 1000, 'paid', 'AUD'], ['2026-02-10', 1000, 'issued', 'AUD'], ['2026-03-10', 1000, 'issued', 'AUD'], ['2026-03-11', 9000, 'draft', 'AUD'], ['2026-03-12', 9000, 'void', 'AUD'], ['2026-03-13', 500, 'issued', 'USD']] as [$date, $amount, $status, $currency]) {
            Invoice::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'number' => 'R'.++$number, 'issue_date' => $date, 'due_date' => $date, 'currency' => $currency, 'status' => $status, 'gst' => true, 'subtotal' => $amount, 'gst_amount' => $amount / 10, 'total' => $amount * 1.1]);
        }
        $result = $this->as('admin')->getJson($url)->assertOk()->json('data.content_return');
        $this->assertEquals([3000, null, null, null, true], [$result['cost'], $result['returned'], $result['ratio'], $result['payback_month'], $result['other_currencies']]);

        // December is before the first invoice. February: 1,500 of 2,000. March: 3,500 of 3,000.
        foreach (['2025-12-31' => 50, '2026-01-31' => 1, '2026-02-28' => 2, '2026-03-31' => 4] as $date => $count) {
            ClientMetric::query()->create(['workspace_id' => $this->space->id, 'client_id' => $this->account->id, 'date' => $date, 'source' => 'import', 'metric' => 'enquiries', 'value' => $count]);
        }
        $this->account->commercial()->update(['enquiry_value' => 500]);
        $result = $this->getJson($url)->json('data.content_return');
        $this->assertEquals([7, 3500, 1.2, 3], [$result['enquiries'], $result['returned'], $result['ratio'], $result['payback_month']]);

        $this->assertNull($this->as('team_leader')->getJson($url)->assertOk()->json('data.content_return'));
        $this->assertStringNotContainsString('content_return', $this->as('client')->getJson($this->url('portal/overview'))->assertOk()->content());
    }
}
