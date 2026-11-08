<?php

namespace Tests\Feature;

use App\Enums\AccountType;
use App\Enums\ControlType;
use App\Enums\Role;
use App\Enums\TaxRole;
use App\Models\Account;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Contact;
use App\Models\TaxCode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class BooksOfAccountsTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, Account> */
    private array $a;

    private Contact $customer;

    private Contact $supplier;

    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2026-11-25 09:00:00');
        $this->actingAsRole(Role::Accountant);
        Company::create(['name' => 'Bayanihan Trading Corp.', 'tin' => '123-456-789-000', 'address' => 'Makati City', 'vat_registered' => true, 'currency' => 'PHP', 'fiscal_year_start_month' => 1]);
        $make = fn (string $code, AccountType $type, array $extra = []) => Account::factory()->type($type)->create(['code' => $code] + $extra);
        $this->a = [
            'cash' => $make('1110', AccountType::Asset, ['name' => 'Cash on Hand', 'is_cash' => true, 'cash_kind' => 'cash']),
            'bank' => $make('1130', AccountType::Asset, ['name' => 'BPI Current', 'is_cash' => true, 'cash_kind' => 'bank']),
            'ar' => $make('1210', AccountType::Asset, ['control_type' => ControlType::Receivable]),
            'input_vat' => $make('1420', AccountType::Asset, ['tax_role' => TaxRole::InputVat]),
            'output_vat' => $make('2210', AccountType::Liability, ['tax_role' => TaxRole::OutputVat]),
            'ewt' => $make('2230', AccountType::Liability, ['tax_role' => TaxRole::EwtPayable]),
            'capital' => $make('3100', AccountType::Equity),
            'sales' => $make('4100', AccountType::Revenue),
            'interest' => $make('4900', AccountType::Revenue, ['name' => 'Interest Income']),
            'supplies' => $make('6010', AccountType::Expense),
            'rent' => $make('6040', AccountType::Expense),
        ];
        $this->customer = Contact::factory()->create(['name' => 'Mabuhay Retail Inc.', 'tin' => '200-333-444-000']);
        $this->supplier = Contact::factory()->supplier()->create(['name' => 'Visayas Supply Co.', 'tin' => '300-111-222-000']);
        $this->scenario();
    }

    private function code(?string $c): ?int
    {
        return $c ? TaxCode::where('code', $c)->value('id') : null;
    }

    /** @param list<array{0:string, 1:string|int, 2:string|int, 3?:?string, 4?:?string, 5?:?int}> $lines */
    private function entry(string $date, string $description, array $lines, bool $post = true): int
    {
        $id = $this->postJson('/api/v1/journal-entries', [
            'entry_date' => $date,
            'description' => $description,
            'lines' => array_map(fn ($l) => [
                'account_id' => $this->a[$l[0]]->id, 'debit' => (string) $l[1], 'credit' => (string) $l[2],
                'vat_code_id' => $this->code($l[3] ?? null), 'ewt_code_id' => $this->code($l[4] ?? null), 'contact_id' => $l[5] ?? null,
            ], $lines),
        ])->assertCreated()->json('data.id');
        if ($post) {
            $this->postJson("/api/v1/journal-entries/{$id}/post")->assertOk();
        }

        return $id;
    }

    private function invoice(string $date, string $price): int
    {
        $id = $this->postJson('/api/v1/sales-invoices', [
            'contact_id' => $this->customer->id, 'invoice_date' => $date,
            'lines' => [['description' => 'Rice', 'quantity' => '1', 'unit_price' => $price, 'account_id' => $this->a['sales']->id, 'vat_code_id' => $this->code('VAT12')]],
        ])->assertCreated()->json('data.id');
        $this->postJson("/api/v1/sales-invoices/{$id}/issue")->assertOk();

        return $id;
    }

    private function scenario(): void
    {
        // Before the period: opening cash for the general ledger.
        $this->entry('2026-10-31', 'Owner investment', [['cash', '1000.00', 0], ['capital', 0, '1000.00']]);

        $this->invoice('2026-11-10', '10000.00');                     // SI-000001: 10,000 + 1,200 VAT
        $void = $this->invoice('2026-11-12', '2000.00');              // SI-000002, voided below
        $this->postJson("/api/v1/sales-invoices/{$void}/void", ['reason' => 'Wrong customer'])->assertOk();

        $this->entry('2026-11-05', 'Cash sale, export', [['cash', '5000.00', 0], ['sales', 0, '5000.00', 'VAT0']]);
        $this->entry('2026-11-06', 'Bank interest', [['bank', '300.00', 0], ['interest', 0, '300.00']]);
        $this->entry('2026-11-11', 'Office supplies', [
            ['supplies', '3000.00', 0, 'VAT12', 'WC158', $this->supplier->id], ['input_vat', '360.00', 0], ['ewt', 0, '30.00'], ['bank', 0, '3330.00'],
        ]);
        $this->postJson('/api/v1/transfers', ['date' => '2026-11-20', 'from_account_id' => $this->a['bank']->id, 'to_account_id' => $this->a['cash']->id, 'amount' => '1000.00'])->assertCreated();
        $voided = $this->entry('2026-11-15', 'Rent, posted by mistake', [['rent', '100.00', 0], ['cash', 0, '100.00']]);
        $this->postJson("/api/v1/journal-entries/{$voided}/void", ['reason' => 'Duplicate'])->assertOk();

        // After the period: ignored.
        $this->entry('2026-12-01', 'December sale', [['cash', '50.00', 0], ['sales', 0, '50.00', 'VAT0']]);
    }

    private function book(string $book): array
    {
        return $this->getJson("/api/v1/books/{$book}?from=2026-11-01&to=2026-11-30")->assertOk()->json('data');
    }

    /** Rows of the given kind, as cell lists. */
    private function rows(array $data, string $kind = 'row'): array
    {
        return array_values(array_map(fn ($r) => $r['cells'], array_filter($data['table']['rows'], fn ($r) => $r['kind'] === $kind)));
    }

    private function assertTiesOut(array $data): void
    {
        foreach ($data['checks'] as $c) {
            $this->assertTrue($c['ok'], "{$c['label']}: {$c['book']} vs {$c['expected']}");
        }
    }

    public function test_sales_book_lists_documents_with_void_marks_and_ties_to_the_vat_summary(): void
    {
        $data = $this->book('sales');
        $rows = $this->rows($data);

        $this->assertSame(['2026-11-05', '2026-11-06', '2026-11-10', '2026-11-12', '2026-11-12'], array_column($rows, 0));
        // Invoice 1: customer, TIN, vatable 10,000, output VAT 1,200, total 11,200.
        $this->assertSame(['SI-000001', 'Mabuhay Retail Inc.', '200-333-444-000', 1000000, 0, 0, 0, 120000, 1120000, ''], array_slice($rows[2], 2));
        // The voided invoice stays, marked, and its reversal cancels it.
        $this->assertSame(['SI-000002', 'Voided'], [$rows[3][2], $rows[3][11]]);
        $this->assertSame([-200000, -24000], [$rows[4][5], $rows[4][9]]);
        $this->assertStringStartsWith('Reversal of JE-', $rows[4][11]);
        // Interest income has no VAT code.
        $this->assertSame([0, 30000], [$rows[1][5], $rows[1][8]]);

        $total = $this->rows($data, 'total')[0];
        $this->assertSame([1000000, 500000, 0, 30000, 120000, 1650000], array_slice($total, 5, 6));
        $this->assertCount(2, $data['checks']);
        $this->assertTiesOut($data);
    }

    public function test_purchase_book_shows_supplier_vat_and_withholding(): void
    {
        $data = $this->book('purchases');
        $rows = $this->rows($data);

        $this->assertCount(1, $rows);
        $this->assertSame(['Visayas Supply Co.', '300-111-222-000', 300000, 0, 0, 36000, 3000, 336000], array_slice($rows[0], 3, 8));
        $this->assertTiesOut($data);
    }

    public function test_cash_journals_tie_to_cash_account_movement_and_show_kinds(): void
    {
        $receipts = $this->book('cash-receipts');
        // Cash sale, interest and the transfer into cash; invoices are on account (no cash).
        $this->assertSame(['Cash sale, export', 'Bank interest', 'Transfer from BPI Current to Cash on Hand'],
            array_map(fn ($r) => $r[5], array_filter($this->rows($receipts, 'section'), fn ($r) => $r[0] !== '')));
        $total = $this->rows($receipts, 'total')[0];
        $this->assertSame(['Total received', 630000], [$total[4], $total[6]]);
        $this->assertSame([['Cash', 600000], ['Banks', 30000]], $this->kindTotals($receipts));
        $this->assertTiesOut($receipts);

        $paid = $this->book('cash-disbursements');
        $this->assertSame(433000, $this->rows($paid, 'total')[0][7]); // supplies 3,330 + transfer 1,000; the voided rent is left out
        $this->assertTiesOut($paid);
    }

    /** [kind label, amount of its first account] pairs, read from the kind sections. */
    private function kindTotals(array $data): array
    {
        $out = [];
        $rows = $data['table']['rows'];
        foreach ($rows as $i => $r) {
            if ($r['kind'] === 'section' && $r['cells'][0] === '' && in_array($r['cells'][4], ['Cash', 'Banks', 'E-wallets'], true)) {
                $out[] = [$r['cells'][4], $rows[$i + 1]['cells'][6]];
            }
        }

        return $out;
    }

    public function test_general_journal_marks_voided_entries_and_balances(): void
    {
        $data = $this->book('general-journal');
        $headers = $this->rows($data, 'section');

        $this->assertSame(8, count($headers)); // 2 invoices, 1 reversal, 4 manual, 1 transfer
        $void = collect($headers)->first(fn ($h) => str_contains($h[4], 'Rent'));
        $this->assertSame('[VOID] Rent, posted by mistake', $void[4]);
        $total = $this->rows($data, 'total')[0];
        $this->assertSame($total[5], $total[6]);
        $this->assertTiesOut($data);
    }

    public function test_general_ledger_has_opening_running_and_closing_balances(): void
    {
        $data = $this->book('general-ledger');
        $rows = $data['table']['rows'];
        $start = array_search('1110 Cash on Hand (Asset)', array_map(fn ($r) => $r['cells'][2], $rows), true);

        $this->assertSame(['Opening balance', 100000], [$rows[$start + 1]['cells'][2], $rows[$start + 1]['cells'][5]]);
        $this->assertSame([500000, 600000], [$rows[$start + 2]['cells'][3], $rows[$start + 2]['cells'][5]]);
        $closing = collect(array_slice($rows, $start))->first(fn ($r) => $r['kind'] === 'total');
        $this->assertSame(['Closing balance', 600000, 0, 700000], [$closing['cells'][2], $closing['cells'][3], $closing['cells'][4], $closing['cells'][5]]);
        $this->assertTiesOut($data);
    }

    public function test_exports_are_audited_and_have_company_header(): void
    {
        $csv = $this->get('/api/v1/books/sales/export?format=csv&from=2026-11-01&to=2026-11-30')->assertOk()
            ->assertHeader('Content-Type', 'text/csv; charset=UTF-8')->getContent();
        $this->assertStringContainsString('Sales book', $csv);
        $this->assertStringContainsString('SI-000001,"Mabuhay Retail Inc.",200-333-444-000,10000.00', $csv);
        $this->assertStringContainsString('Output VAT vs VAT summary', $csv);

        $pdf = $this->get('/api/v1/books/general-journal/export?format=pdf&from=2026-11-01&to=2026-11-30')->assertOk()
            ->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF', $pdf->getContent());

        $logs = AuditLog::where('action', 'exported')->get()->map(fn ($l) => $l->new_values['export'])->all();
        $this->assertSame(['book-sales', 'book-general-journal'], $logs);
    }

    public function test_validation(): void
    {
        $this->getJson('/api/v1/books/sales')->assertStatus(422)->assertJsonValidationErrors(['from', 'to']);
        $this->getJson('/api/v1/books/sales?from=2026-11-30&to=2026-11-01')->assertStatus(422)->assertJsonValidationErrors('to');
        $this->getJson('/api/v1/books/sales?from=2025-01-01&to=2026-11-30')->assertStatus(422)->assertJsonPath('errors.to.0', 'Choose a period of up to one year.');
        $this->getJson('/api/v1/books/payroll?from=2026-11-01&to=2026-11-30')->assertNotFound();
        $this->getJson('/api/v1/books/sales/export?format=xlsx&from=2026-11-01&to=2026-11-30')->assertStatus(422)->assertJsonValidationErrors('format');
    }
}
