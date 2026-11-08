<?php

namespace App\Services;

use App\Enums\AccountType;
use App\Enums\CashKind;
use App\Enums\EntryStatus;
use App\Enums\InvoiceStatus;
use App\Enums\TaxKind;
use App\Enums\TaxRole;
use App\Enums\VatCategory;
use App\Models\Account;
use App\Models\Contact;
use App\Models\JournalEntry;
use App\Models\JournalLine;
use App\Models\PurchaseBill;
use App\Models\SalesInvoice;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * BIR books of accounts (simple journal style) for a date range, from posted entries:
 * general journal, general ledger, sales book, purchase book, cash receipts journal and
 * cash disbursements journal.
 *
 * Each book is a ReportTables-shaped table (so the screen, CSV and PDF show the same figures)
 * plus tie-out checks against the VAT summary and the movement on cash accounts.
 * Voided documents stay in the books: their original entry is marked void and the reversal
 * appears on its own date. Manually voided entries are listed in the general journal with no
 * amounts. Amounts are integer cents.
 */
class BooksOfAccountsService
{
    public const BOOKS = [
        'general-journal' => 'General journal',
        'general-ledger' => 'General ledger',
        'sales' => 'Sales book',
        'purchases' => 'Purchase book',
        'cash-receipts' => 'Cash receipts journal',
        'cash-disbursements' => 'Cash disbursements journal',
    ];

    public function __construct(private VatSummaryService $vat) {}

    /** @return array{book:string, from:string, to:string, table:array, checks:list<array{label:string, book:int, expected:int, ok:bool}>} */
    public function book(string $book, string $from, string $to): array
    {
        [$table, $checks] = match ($book) {
            'general-journal' => $this->generalJournal($from, $to),
            'general-ledger' => $this->generalLedger($from, $to),
            'sales' => $this->salesBook($from, $to),
            'purchases' => $this->purchaseBook($from, $to),
            'cash-receipts' => $this->cashJournal($from, $to, receipts: true),
            'cash-disbursements' => $this->cashJournal($from, $to, receipts: false),
        };

        foreach ($checks as $c) {
            $table['notes'][] = sprintf('%s: %s (book) vs %s — %s', $c['label'], self::fmt($c['book']), self::fmt($c['expected']), $c['ok'] ? 'ties out' : 'DOES NOT TIE OUT');
        }

        return ['book' => $book, 'from' => $from, 'to' => $to, 'table' => $table, 'checks' => $checks];
    }

    private function generalJournal(string $from, string $to): array
    {
        $entries = $this->entries($from, $to, withVoided: true);
        $rows = [];
        $debit = $credit = 0;
        foreach ($entries as $e) {
            $void = $e->status === EntryStatus::Voided;
            $rows[] = $this->row([$this->date($e), $e->number, (string) $e->reference, '', $this->describe($e, $void ? 'VOID' : null), '', ''], 'section');
            if ($void) {
                $rows[] = $this->row(['', '', '', '', 'Voided: '.$e->void_reason.' (no amounts posted)', '', '']);

                continue;
            }
            foreach ($e->lines as $l) {
                $rows[] = $this->row(['', '', '', $this->account($l->account), $this->particulars($l), $l->debit ?: '', $l->credit ?: '']);
                $debit += $l->debit;
                $credit += $l->credit;
            }
        }
        $rows[] = $this->row(['', '', '', '', 'Total', $debit, $credit], 'total');

        return [
            $this->table('General journal', $from, $to, ['Date', 'Entry', 'Reference', 'Account', 'Particulars', 'Debit', 'Credit'], [5, 6], $rows),
            [$this->check('Debits equal credits', $debit, $credit)],
        ];
    }

    private function generalLedger(string $from, string $to): array
    {
        $opening = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->where('journal_entries.status', EntryStatus::Posted->value)
            ->whereDate('journal_entries.entry_date', '<', $from)
            ->groupBy('journal_lines.account_id')
            ->selectRaw('journal_lines.account_id, SUM(journal_lines.debit) as debit, SUM(journal_lines.credit) as credit')
            ->get()->keyBy('account_id');

        $lines = $this->entries($from, $to)->flatMap(fn ($e) => $e->lines->map(fn ($l) => [$e, $l]))->groupBy(fn ($pair) => $pair[1]->account_id);

        $accounts = Account::query()->whereIn('id', $opening->keys()->merge($lines->keys())->unique())->orderBy('code')->get();
        $rows = [];
        $debit = $credit = 0;
        foreach ($accounts as $account) {
            $o = $opening->get($account->id);
            $balance = $o ? $account->type->balance((int) $o->debit, (int) $o->credit) : 0;
            $pairs = $lines->get($account->id, collect());
            if ($balance === 0 && $pairs->isEmpty()) {
                continue;
            }
            $rows[] = $this->row(['', '', $this->account($account).' ('.ucfirst($account->type->value).')', '', '', ''], 'section');
            $rows[] = $this->row(['', '', 'Opening balance', '', '', $balance]);
            foreach ($pairs as [$e, $l]) {
                $balance += $account->type->balance($l->debit, $l->credit);
                $rows[] = $this->row([$this->date($e), $e->number, $this->describe($e, null, $l->memo), $l->debit ?: '', $l->credit ?: '', $balance]);
                $debit += $l->debit;
                $credit += $l->credit;
            }
            $rows[] = $this->row(['', '', 'Closing balance', (int) $pairs->sum(fn ($p) => $p[1]->debit), (int) $pairs->sum(fn ($p) => $p[1]->credit), $balance], 'total');
        }
        $rows[] = $this->row(['', '', 'Total movement, all accounts', $debit, $credit, ''], 'total');

        return [
            $this->table('General ledger', $from, $to, ['Date', 'Entry', 'Particulars', 'Debit', 'Credit', 'Balance'], [3, 4, 5], $rows,
                ['Balances are in each account\'s normal direction (debit for assets and expenses, credit for the rest).']),
            [$this->check('Debits equal credits', $debit, $credit)],
        ];
    }

    private function salesBook(string $from, string $to): array
    {
        $entries = $this->entries($from, $to)->reject(fn ($e) => $e->is_closing)
            ->filter(fn ($e) => $e->lines->contains(fn ($l) => $l->account->type === AccountType::Revenue));
        $invoices = SalesInvoice::query()->with('contact')->whereIn('id', $entries->where('source_type', SalesInvoiceService::SOURCE)->pluck('source_id'))->get()->keyBy('id');

        $rows = [];
        $totals = array_fill(0, 6, 0);
        foreach ($entries as $e) {
            $coded = $this->vatCoded($e);
            $amounts = [0, 0, 0, 0]; // vatable, zero-rated, exempt, not VAT-coded
            $vat = 0;
            foreach ($e->lines as $l) {
                if ($l->account->type === AccountType::Revenue) {
                    $amounts[$this->categoryIndex($l)] += $l->credit - $l->debit;
                } elseif ($coded && $l->account->tax_role === TaxRole::OutputVat) {
                    $vat += $l->credit - $l->debit;
                }
            }
            $invoice = $e->source_type === SalesInvoiceService::SOURCE ? $invoices->get($e->source_id) : null;
            $contact = $invoice?->contact ?? $this->contactOf($e);
            $amounts = [...$amounts, $vat, array_sum($amounts) + $vat];
            foreach ($amounts as $i => $v) {
                $totals[$i] += $v;
            }
            $rows[] = $this->row([
                $this->date($e), $e->number, $invoice?->number ?? (string) $e->reference, $contact?->name ?? '', (string) $contact?->tin,
                ...$amounts, $this->documentStatus($e, $invoice?->status),
            ]);
        }
        $rows[] = $this->row(['', '', '', 'Total', '', ...$totals, ''], 'total');

        $vat = $this->vat->forRange($from, $to)['total'];

        return [
            $this->table('Sales book', $from, $to,
                ['Date', 'Entry', 'Invoice no.', 'Customer', 'TIN', 'Vatable sales', 'Zero-rated', 'Exempt', 'Not VAT-coded', 'Output VAT', 'Total', 'Status'],
                [5, 6, 7, 8, 9, 10], $rows,
                ['Revenue entries from posted journal entries (issued invoices and other revenue). Returns and reversals show as negative amounts.']),
            [
                $this->check('Output VAT vs VAT summary', $totals[4], $vat['output_vat']),
                $this->check('Vatable, zero-rated and exempt sales vs VAT summary', $totals[0] + $totals[1] + $totals[2], $vat['sales']['total']),
            ],
        ];
    }

    private function purchaseBook(string $from, string $to): array
    {
        $entries = $this->entries($from, $to)->reject(fn ($e) => $e->is_closing)
            ->filter(fn ($e) => $e->source_type === PurchaseBillService::SOURCE
                || $e->lines->contains(fn ($l) => ($l->vatCode?->kind === TaxKind::Vat && $l->account->type !== AccountType::Revenue) || $l->ewtCode !== null));
        $bills = PurchaseBill::query()->with('contact')->whereIn('id', $entries->where('source_type', PurchaseBillService::SOURCE)->pluck('source_id'))->get()->keyBy('id');

        $rows = [];
        $totals = array_fill(0, 6, 0);
        foreach ($entries as $e) {
            $coded = $this->vatCoded($e);
            $amounts = [0, 0, 0]; // vatable, zero-rated, exempt
            $inputVat = $withheld = 0;
            foreach ($e->lines as $l) {
                if ($l->vatCode?->kind === TaxKind::Vat && $l->account->type !== AccountType::Revenue) {
                    $amounts[$this->categoryIndex($l)] += $l->debit - $l->credit;
                }
                if ($coded && $l->account->tax_role === TaxRole::InputVat) {
                    $inputVat += $l->debit - $l->credit;
                }
                if ($l->account->tax_role === TaxRole::EwtPayable) {
                    $withheld += $l->credit - $l->debit;
                }
            }
            $bill = $e->source_type === PurchaseBillService::SOURCE ? $bills->get($e->source_id) : null;
            $contact = $bill?->contact ?? $this->contactOf($e);
            $amounts = [...$amounts, $inputVat, $withheld, array_sum($amounts) + $inputVat];
            foreach ($amounts as $i => $v) {
                $totals[$i] += $v;
            }
            $rows[] = $this->row([
                $this->date($e), $e->number, $bill ? (string) ($bill->supplier_invoice_number ?: $bill->number) : (string) $e->reference,
                $contact?->name ?? '', (string) $contact?->tin, ...$amounts, $this->documentStatus($e, $bill?->status),
            ]);
        }
        $rows[] = $this->row(['', '', '', 'Total', '', ...$totals, ''], 'total');

        $vat = $this->vat->forRange($from, $to)['total'];

        return [
            $this->table('Purchase book', $from, $to,
                ['Date', 'Entry', 'Supplier invoice no.', 'Supplier', 'TIN', 'Vatable purchases', 'Zero-rated', 'Exempt', 'Input VAT', 'Tax withheld', 'Total', 'Status'],
                [5, 6, 7, 8, 9, 10], $rows,
                ['Recorded bills and other VAT- or withholding-coded purchases. Total is the purchase amount plus input VAT, before withholding.']),
            [
                $this->check('Input VAT vs VAT summary', $totals[3], $vat['input_vat']),
                $this->check('Purchases vs VAT summary', $totals[0] + $totals[1] + $totals[2], $vat['purchases']['total']),
            ],
        ];
    }

    private function cashJournal(string $from, string $to, bool $receipts): array
    {
        $isCashSide = fn (JournalLine $l) => $l->account->is_cash && ($receipts ? $l->debit > 0 : $l->credit > 0);
        $entries = $this->entries($from, $to)->filter(fn ($e) => $e->lines->contains($isCashSide));

        $rows = [];
        $byAccount = [];
        foreach ($entries as $e) {
            $contact = $this->contactOf($e);
            $rows[] = $this->row([$this->date($e), $e->number, (string) $e->reference, $contact?->name ?? '', '', $this->describe($e), '', ''], 'section');
            foreach ($e->lines as $l) {
                $rows[] = $this->row(['', '', '', '', $this->account($l->account), (string) $l->memo, $l->debit ?: '', $l->credit ?: '']);
                if ($isCashSide($l)) {
                    $byAccount[$l->account_id] = ($byAccount[$l->account_id] ?? 0) + ($receipts ? $l->debit : $l->credit);
                }
            }
        }

        $total = array_sum($byAccount);
        $label = $receipts ? 'received' : 'paid out';
        $rows[] = $this->row(['', '', '', '', "Total {$label}", '', $receipts ? $total : '', $receipts ? '' : $total], 'total');
        $accounts = Account::query()->whereIn('id', array_keys($byAccount))->orderBy('code')->get();
        foreach (CashKind::cases() as $kind) {
            $ofKind = $accounts->filter(fn ($a) => ($a->cash_kind ?? CashKind::Cash) === $kind);
            if ($ofKind->isEmpty()) {
                continue;
            }
            $rows[] = $this->row(['', '', '', '', match ($kind) {
                CashKind::Cash => 'Cash', CashKind::Bank => 'Banks', CashKind::Ewallet => 'E-wallets'
            }, '', '', ''], 'section');
            foreach ($ofKind as $a) {
                $amount = $byAccount[$a->id];
                $rows[] = $this->row(['', '', '', '', $this->account($a), '', $receipts ? $amount : '', $receipts ? '' : $amount]);
            }
        }

        $movement = DB::table('journal_lines')
            ->join('journal_entries', 'journal_entries.id', '=', 'journal_lines.journal_entry_id')
            ->join('accounts', 'accounts.id', '=', 'journal_lines.account_id')
            ->where('journal_entries.status', EntryStatus::Posted->value)
            ->where('accounts.is_cash', true)
            ->whereDate('journal_entries.entry_date', '>=', $from)
            ->whereDate('journal_entries.entry_date', '<=', $to)
            ->sum($receipts ? 'journal_lines.debit' : 'journal_lines.credit');

        return [
            $this->table($receipts ? 'Cash receipts journal' : 'Cash disbursements journal', $from, $to,
                ['Date', 'Entry', 'Reference', 'Payee / payor', 'Account', 'Particulars', 'Debit', 'Credit'], [6, 7], $rows,
                [$receipts ? 'Entries that put money into cash, bank or e-wallet accounts, with the offsetting accounts.' : 'Entries that took money out of cash, bank or e-wallet accounts, with the offsetting accounts.']),
            [$this->check($receipts ? 'Total received vs debits to cash accounts' : 'Total paid out vs credits to cash accounts', $total, (int) $movement)],
        ];
    }

    /** @return Collection<int, JournalEntry> */
    private function entries(string $from, string $to, bool $withVoided = false): Collection
    {
        return JournalEntry::query()
            ->with(['lines' => fn ($q) => $q->orderBy('id'), 'lines.account', 'lines.contact', 'lines.vatCode', 'lines.ewtCode', 'reversalOf:id,number'])
            ->whereIn('status', $withVoided ? [EntryStatus::Posted, EntryStatus::Voided] : [EntryStatus::Posted])
            ->whereDate('entry_date', '>=', $from)
            ->whereDate('entry_date', '<=', $to)
            ->orderBy('entry_date')->orderBy('number')->orderBy('id')
            ->get();
    }

    private function vatCoded(JournalEntry $e): bool
    {
        return $e->lines->contains(fn ($l) => $l->vatCode?->kind === TaxKind::Vat);
    }

    /** 0 vatable, 1 zero-rated, 2 exempt, 3 not VAT-coded. */
    private function categoryIndex(JournalLine $l): int
    {
        if ($l->vatCode?->kind !== TaxKind::Vat) {
            return 3;
        }

        return match ($l->vatCode->vat_category) {
            VatCategory::ZeroRated => 1,
            VatCategory::Exempt => 2,
            default => 0,
        };
    }

    private function contactOf(JournalEntry $e): ?Contact
    {
        return $e->lines->first(fn ($l) => $l->contact !== null)?->contact;
    }

    private function documentStatus(JournalEntry $e, ?InvoiceStatus $document): string
    {
        return match (true) {
            $e->reversal_of_id !== null => 'Reversal of '.$e->reversalOf?->number,
            $document === InvoiceStatus::Voided => 'Voided',
            default => '',
        };
    }

    private function describe(JournalEntry $e, ?string $flag = null, ?string $memo = null): string
    {
        $text = trim($e->description.($memo ? " — {$memo}" : ''));
        if ($e->reversal_of_id !== null && $e->reversalOf) {
            $text .= " (reverses {$e->reversalOf->number})";
        }

        return $flag ? "[{$flag}] {$text}" : $text;
    }

    private function particulars(JournalLine $l): string
    {
        return trim(($l->contact ? $l->contact->name : '').($l->contact && $l->memo ? ' — ' : '').(string) $l->memo);
    }

    private function account(Account $a): string
    {
        return "{$a->code} {$a->name}";
    }

    private function date(JournalEntry $e): string
    {
        return $e->entry_date->format('Y-m-d');
    }

    private function check(string $label, int $book, int $expected): array
    {
        return ['label' => $label, 'book' => $book, 'expected' => $expected, 'ok' => $book === $expected];
    }

    private function row(array $cells, string $kind = 'row'): array
    {
        return ['cells' => $cells, 'kind' => $kind];
    }

    private function table(string $title, string $from, string $to, array $columns, array $money, array $rows, array $notes = []): array
    {
        $period = CarbonImmutable::parse($from)->format('M j, Y').' to '.CarbonImmutable::parse($to)->format('M j, Y');

        return compact('title', 'period', 'columns', 'money', 'rows', 'notes');
    }

    private static function fmt(int $cents): string
    {
        return '₱'.Exports\Exporter::pesos($cents, true);
    }
}
