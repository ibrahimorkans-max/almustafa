<?php

declare(strict_types=1);

namespace App\Domain\Accounts;

use App\Models\Accounts\PaperRecord;
use App\Models\Accounts\PaymentAllocation;
use App\Models\Accounts\PurchaseBill;
use App\Models\Accounts\ReceiptAllocation;
use App\Models\Accounts\Voucher;
use App\Models\Claims\Claim;
use App\Models\Inventory\StockEntry;
use App\Models\Masters\Product;
use App\Models\Sales\QuickBillLine;
use App\Models\Sales\SalesBill;
use Illuminate\Support\Collection;

/**
 * The product a party's account entry is about, for the statement: from the bill, quick bill, claim or old paper record
 * the voucher was made for; a payment or receipt shows the products of the bills it settles. An entry that is not about
 * a product (an advance, an opening balance, a journal) has none.
 */
final class VoucherProducts
{
    /**
     * @param  list<string>  $numbers  voucher numbers
     * @return array<string, string> voucher number => "Super Kernel, Rice bran"
     */
    public function forNumbers(array $numbers): array
    {
        $vouchers = collect();
        foreach (array_chunk(array_values(array_unique($numbers)), 1000) as $chunk) {
            $vouchers = $vouchers->concat(Voucher::query()->whereIn('number', $chunk)->get(['id', 'number', 'source_type', 'source_id']));
        }
        $bySource = $vouchers->whereNotNull('source_id')->groupBy('source_type')->map(fn (Collection $v) => $v->pluck('source_id')->unique()->values()->all());
        $ids = fn (string $type): array => $bySource[$type] ?? [];

        $names = [];   // "source_type:source_id" => list of names
        $add = function (string $type, ?string $id, ?string $name) use (&$names): void {
            if ($id !== null && filled($name) && ! in_array($name, $names["{$type}:{$id}"] ?? [], true)) {
                $names["{$type}:{$id}"][] = (string) $name;
            }
        };

        // Which bills the payments, receipts and claims are about.
        $payments = PaymentAllocation::query()->whereIn('payment_id', $ids('payment'))->get(['payment_id', 'purchase_bill_id']);
        $receipts = ReceiptAllocation::query()->whereIn('voucher_id', $vouchers->pluck('id'))->get(['voucher_id', 'sales_bill_id']);
        $claims = Claim::query()->whereIn('id', $ids('claim'))->get(['id', 'document_id']);
        $purchase = $this->productOf(PurchaseBill::class, [...$ids('purchase_bill'), ...$payments->pluck('purchase_bill_id')->all(), ...$claims->pluck('document_id')->all()]);
        $sales = $this->productOf(SalesBill::class, [...$ids('sales_bill'), ...$receipts->pluck('sales_bill_id')->all(), ...$claims->pluck('document_id')->all()]);
        foreach ($ids('purchase_bill') as $id) {
            $add('purchase_bill', $id, $purchase[$id] ?? null);
        }
        foreach ($ids('sales_bill') as $id) {
            $add('sales_bill', $id, $sales[$id] ?? null);
        }
        foreach ($payments as $p) {
            $add('payment', $p->payment_id, $purchase[$p->purchase_bill_id] ?? null);
        }
        foreach ($claims as $c) {
            $add('claim', $c->id, $purchase[$c->document_id] ?? $sales[$c->document_id] ?? null);
        }
        foreach (QuickBillLine::query()->whereIn('quick_bill_id', $ids('quick_bill'))->orderBy('line_no')->get(['quick_bill_id', 'description']) as $l) {
            $add('quick_bill', $l->quick_bill_id, $l->description);
        }
        $papers = PaperRecord::query()->whereIn('id', $ids(PaperRecords::SOURCE))->get(['id', 'details', 'stock_entry_id']);
        $stock = StockEntry::query()->whereIn('id', $papers->pluck('stock_entry_id')->filter())->pluck('product_id', 'id');
        $products = Product::query()->withArchived()->whereIn('id', $stock->values())->pluck('name', 'id');
        foreach ($papers as $r) {
            $add(PaperRecords::SOURCE, $r->id, $r->details['product'] ?? $products[$stock[$r->stock_entry_id] ?? ''] ?? null);
        }

        $settled = $receipts->groupBy('voucher_id');
        $out = [];
        foreach ($vouchers as $v) {
            $list = $names["{$v->source_type}:{$v->source_id}"] ?? [];
            foreach ($settled[$v->id] ?? [] as $r) {
                $list[] = $sales[$r->sales_bill_id] ?? null;
            }
            $list = array_values(array_unique(array_filter($list)));
            if ($list !== []) {
                $out[$v->number] = implode(', ', $list);
            }
        }

        return $out;
    }

    /**
     * Adds 'product' and 'receipt_no' (the printed receipt's number) to statement lines that carry their voucher 'number'.
     *
     * @param  list<array<string, mixed>>  $lines
     * @return list<array<string, mixed>>
     */
    public function addTo(array $lines): array
    {
        $names = $lines === [] ? [] : $this->forNumbers(array_column($lines, 'number'));

        $receipts = $lines === [] ? [] : app(PrintedReceipts::class)->forVouchers(array_column($lines, 'number'));

        return array_map(fn (array $l) => $l + ['product' => $names[$l['number']] ?? null, 'receipt_no' => $receipts[$l['number']] ?? null], $lines);
    }

    /**
     * @param  class-string<PurchaseBill|SalesBill>  $model
     * @param  list<string|null>  $ids
     * @return array<string, string> bill => product name
     */
    private function productOf(string $model, array $ids): array
    {
        $bills = $model::query()->whereIn('id', array_values(array_unique(array_filter($ids))))->pluck('product_id', 'id');
        $names = Product::query()->withArchived()->whereIn('id', $bills->unique()->values())->pluck('name', 'id');

        return $bills->map(fn (?string $product) => (string) ($names[$product] ?? ''))->filter()->all();
    }
}
