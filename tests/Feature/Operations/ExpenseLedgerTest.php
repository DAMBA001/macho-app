<?php

namespace Tests\Feature\Operations;

use App\Models\Expense;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class ExpenseLedgerTest extends TestCase
{
    use CreatesOperations, RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpOperations();
        $this->disk = config('filesystems.disks.operations');
        Storage::fake('operations');
    }

    private array $disk;

    private function input(array $overrides = []): array
    {
        return $overrides + [
            'category' => 'bandwidth',
            'description' => 'Fibre uplink',
            'amount' => '250,000',
            'method' => 'bank',
            'reference' => 'TX-100',
            'incurred_on' => '2026-12-05',
        ];
    }

    private function pdf(string $name = 'receipt.pdf'): UploadedFile
    {
        return UploadedFile::fake()->createWithContent($name, "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n");
    }

    public function test_staff_can_record_edit_and_delete_an_expense(): void
    {
        $site = $this->site();

        $this->actingAs($this->owner)->get(route('expenses.index'))->assertOk()->assertSee('No expenses yet');
        $this->get(route('expenses.create'))->assertOk();

        $this->post(route('expenses.store'), $this->input(['site_id' => $site->id]))->assertRedirect();

        $expense = Expense::query()->sole();
        $this->assertSame(250000, $expense->amount_minor);
        $this->assertSame('UGX', $expense->currency);
        $this->assertSame($site->id, (int) $expense->site_id);
        $this->assertSame($this->owner->id, (int) $expense->recorded_by);
        // Midnight in Kampala is 21:00 UTC the day before.
        $this->assertSame('2026-12-04 21:00:00', $expense->incurred_at->utc()->format('Y-m-d H:i:s'));
        $this->assertSame(1, $this->audited('expense.created'));

        $this->get(route('expenses.show', $expense))->assertOk()->assertSee('Fibre uplink')->assertSee('5 Dec 2026')->assertSee('Main site');
        $this->get(route('expenses.edit', $expense))->assertOk()->assertSee('2026-12-05');

        $this->put(route('expenses.update', $expense), $this->input(['amount' => '300000', 'category' => 'power']))
            ->assertRedirect(route('expenses.show', $expense));
        $expense->refresh();
        $this->assertSame(300000, $expense->amount_minor);
        $this->assertSame('power', $expense->category);
        $this->assertNull($expense->site_id);
        $this->assertSame(1, $this->audited('expense.updated'));

        $this->actingAs($this->owner)->withoutPasswordConfirmation()
            ->delete(route('expenses.destroy', $expense))->assertRedirect(route('password.confirm'));
        $this->assertSame(1, Expense::query()->count());

        $this->actingAs($this->owner)->delete(route('expenses.destroy', $expense))->assertRedirect(route('expenses.index'));
        $this->assertSame(0, Expense::query()->count());
        $this->assertSame(1, $this->audited('expense.deleted'));
    }

    public function test_invalid_expenses_are_refused(): void
    {
        $this->actingAs($this->owner);

        $this->post(route('expenses.store'), $this->input(['amount' => '0']))->assertSessionHasErrors('amount');
        $this->post(route('expenses.store'), $this->input(['amount' => '-5']))->assertSessionHasErrors('amount');
        $this->post(route('expenses.store'), $this->input(['amount' => '10.5']))->assertSessionHasErrors('amount');
        $this->post(route('expenses.store'), $this->input(['amount' => 'abc']))->assertSessionHasErrors('amount');
        $this->post(route('expenses.store'), $this->input(['category' => 'made-up']))->assertSessionHasErrors('category');
        $this->post(route('expenses.store'), $this->input(['method' => 'voucher']))->assertSessionHasErrors('method');
        $this->post(route('expenses.store'), $this->input(['incurred_on' => 'soon']))->assertSessionHasErrors('incurred_on');

        $foreign = $this->site('Rival site', $this->makeAccount('Rival'));
        $this->post(route('expenses.store'), $this->input(['site_id' => $foreign->id]))->assertSessionHasErrors('site_id');
        $this->get(route('expenses.index', ['site_id' => $foreign->id]))->assertSessionHasErrors('site_id');

        $this->assertSame(0, Expense::query()->count());
    }

    public function test_ledger_filters_and_totals_by_category_and_period(): void
    {
        $site = $this->site();
        $at = fn (string $date) => CarbonImmutable::parse($date, 'Africa/Kampala')->utc();

        Expense::factory()->create(['category' => 'bandwidth', 'amount_minor' => 100000, 'incurred_at' => $at('2026-11-10'), 'description' => 'November uplink']);
        Expense::factory()->create(['category' => 'bandwidth', 'amount_minor' => 150000, 'incurred_at' => $at('2026-12-01'), 'description' => 'December uplink', 'site_id' => $site->id]);
        Expense::factory()->create(['category' => 'rent', 'amount_minor' => 50000, 'method' => 'cash', 'incurred_at' => $at('2026-12-20'), 'description' => 'Tower rent']);

        $this->actingAs($this->owner);
        $summary = $this->get(route('expenses.index'))->assertOk()->viewData('summary');

        $this->assertSame(3, $summary['count']);
        $this->assertSame(300000, $summary['totals'][0]->minor);
        $this->assertSame(['bandwidth', 'rent'], array_column($summary['categories'], 'category'));
        $this->assertSame(250000, $summary['categories'][0]['total']->minor);
        $this->assertSame(['December 2026', 'November 2026'], array_column($summary['periods'], 'label'));
        $this->assertSame(200000, $summary['periods'][0]['total']->minor);

        $december = $this->get(route('expenses.index', ['from' => '2026-12-01', 'to' => '2026-12-31']))
            ->assertOk()->assertDontSee('November uplink')->viewData('summary');
        $this->assertSame(200000, $december['totals'][0]->minor);

        $this->assertSame(1, $this->get(route('expenses.index', ['category' => 'rent']))->viewData('summary')['count']);
        $this->assertSame(1, $this->get(route('expenses.index', ['method' => 'cash']))->viewData('summary')['count']);
        $this->assertSame(1, $this->get(route('expenses.index', ['site_id' => $site->id]))->viewData('summary')['count']);
        $this->assertSame(2, $this->get(route('expenses.index', ['q' => 'UPLINK']))->viewData('summary')['count']);
        $this->assertSame(0, $this->get(route('expenses.index', ['q' => '%']))->viewData('summary')['count']);
        $this->assertSame(3, $this->get(route('expenses.index', ['receipt' => 'without']))->viewData('summary')['count']);

        foreach (['day' => 3, 'week' => 3, 'year' => 1] as $period => $buckets) {
            $this->assertCount($buckets, $this->get(route('expenses.index', ['period' => $period]))->assertOk()->viewData('summary')['periods']);
        }

        $this->get(route('expenses.index', ['from' => '2026-12-10', 'to' => '2026-12-01']))->assertSessionHasErrors('to');
        $this->get(route('expenses.index', ['from' => 'nonsense', 'to' => '2026-12-01']))->assertSessionHasErrors('from');
    }

    public function test_receipts_are_stored_privately_and_served_to_authorized_staff(): void
    {
        $this->actingAs($this->owner)->post(route('expenses.store'), $this->input([
            'receipt' => UploadedFile::fake()->image('scan.png', 40, 40),
        ]))->assertRedirect();

        $expense = Expense::query()->sole();
        $first = $expense->receipt_path;
        $this->assertStringStartsWith("accounts/{$this->account->id}/expense-receipts/", $first);
        $this->assertSame('image/png', $expense->receipt_mime);
        $this->assertSame('scan.png', $expense->receipt_name);
        $this->assertArrayNotHasKey('receipt_path', $expense->toArray());
        Storage::disk('operations')->assertExists($first);

        $response = $this->get(route('expenses.receipt', $expense))->assertOk()
            ->assertHeader('Content-Type', 'image/png')
            ->assertHeader('X-Content-Type-Options', 'nosniff');
        $this->assertStringStartsWith('inline', $response->headers->get('Content-Disposition'));
        $this->assertStringStartsWith('attachment', $this->get(route('expenses.receipt', ['expense' => $expense, 'download' => 1]))->headers->get('Content-Disposition'));

        $this->get(route('expenses.show', $expense))->assertOk()->assertSee('scan.png');
        $this->get(route('expenses.edit', $expense))->assertOk()->assertSee('Remove the current receipt');

        $this->put(route('expenses.update', $expense), $this->input(['receipt' => $this->pdf()]))->assertRedirect();
        $expense->refresh();
        $second = $expense->receipt_path;
        Storage::disk('operations')->assertMissing($first);
        Storage::disk('operations')->assertExists($second);
        $this->assertStringStartsWith('attachment', $this->get(route('expenses.receipt', $expense))->assertOk()->headers->get('Content-Disposition'));

        $this->put(route('expenses.update', $expense), $this->input(['remove_receipt' => '1']))->assertRedirect();
        Storage::disk('operations')->assertMissing($second);
        $this->assertFalse($expense->refresh()->hasReceipt());
        $this->get(route('expenses.receipt', $expense))->assertNotFound();

        $this->put(route('expenses.update', $expense), $this->input(['receipt' => $this->pdf()]));
        $third = $expense->refresh()->receipt_path;
        $this->delete(route('expenses.destroy', $expense))->assertRedirect();
        Storage::disk('operations')->assertMissing($third);
    }

    public function test_only_images_and_pdfs_within_the_limit_are_accepted(): void
    {
        $this->actingAs($this->owner);

        $files = [
            UploadedFile::fake()->createWithContent('receipt.svg', '<svg xmlns="http://www.w3.org/2000/svg"><script>alert(1)</script></svg>'),
            UploadedFile::fake()->createWithContent('receipt.png', '<html><script>alert(1)</script></html>'),
            UploadedFile::fake()->createWithContent('receipt.pdf', 'not a pdf'),
            UploadedFile::fake()->image('receipt.gif', 20, 20),
            $this->pdf('receipt.html'),
            UploadedFile::fake()->image('big.png', 20, 20)->size(config('operations.expenses.receipts.max_kilobytes') + 1),
        ];

        foreach ($files as $file) {
            $this->post(route('expenses.store'), $this->input(['receipt' => $file]))->assertSessionHasErrors('receipt');
        }

        $this->assertSame(0, Expense::query()->count());
        $this->assertSame([], Storage::disk('operations')->allFiles());
    }

    public function test_receipt_disk_is_private(): void
    {
        $disk = $this->disk;

        $this->assertSame('private', $disk['visibility']);
        $this->assertFalse($disk['serve']);
        $this->assertStringNotContainsString(public_path(), $disk['root']);
    }

    public function test_expense_permissions(): void
    {
        $expense = Expense::factory()->create();

        $this->get(route('expenses.index'))->assertRedirect(route('login'));

        foreach (['support', 'sales', 'technician', 'viewer'] as $role) {
            $this->actingAs($this->member($role));
            $this->get(route('expenses.index'))->assertForbidden();
            $this->get(route('expenses.show', $expense))->assertForbidden();
            $this->get(route('expenses.receipt', $expense))->assertForbidden();
            $this->get(route('expenses.create'))->assertForbidden();
            $this->post(route('expenses.store'), $this->input())->assertForbidden();
            $this->put(route('expenses.update', $expense), $this->input())->assertForbidden();
            $this->delete(route('expenses.destroy', $expense))->assertForbidden();
        }

        $this->actingAs($this->member('finance'));
        $this->get(route('expenses.index'))->assertOk();
        $this->post(route('expenses.store'), $this->input())->assertRedirect();
        $this->assertSame(2, Expense::query()->count());
    }

    public function test_expenses_of_other_accounts_are_hidden(): void
    {
        $rival = $this->makeAccount('Rival');
        $theirs = $this->as($rival, fn () => Expense::factory()->create([
            'description' => 'Rival secret cost',
            'receipt_path' => "accounts/{$rival->id}/expense-receipts/x.pdf",
            'receipt_mime' => 'application/pdf',
        ]));
        Storage::disk('operations')->put($theirs->receipt_path, '%PDF-1.4');

        $this->actingAs($this->owner);
        $this->get(route('expenses.index'))->assertOk()->assertDontSee('Rival secret cost');
        $this->get(route('expenses.show', $theirs))->assertNotFound();
        $this->get(route('expenses.edit', $theirs))->assertNotFound();
        $this->get(route('expenses.receipt', $theirs))->assertNotFound();
        $this->put(route('expenses.update', $theirs), $this->input())->assertNotFound();
        $this->delete(route('expenses.destroy', $theirs))->assertNotFound();

        // A stored path outside this account's folder is never served.
        $mine = Expense::factory()->create(['receipt_path' => $theirs->receipt_path, 'receipt_mime' => 'application/pdf']);
        $this->get(route('expenses.receipt', $mine))->assertNotFound();

        $this->assertSame(1, $this->as($rival, fn () => Expense::query()->count()));
    }
}
