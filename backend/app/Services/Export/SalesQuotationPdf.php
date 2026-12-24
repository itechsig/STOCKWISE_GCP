<?php

namespace App\Services\Export;

use App\Models\SalesQuotation;
use App\Services\Mrp\MrpQty;
use App\Services\SalesOrderService;
use App\Support\SalesRows;

/** The quotation as the customer gets it by email: A4, as many pages as its lines and terms need. */
class SalesQuotationPdf
{
    private const LEFT = 15.0;

    private const WIDTH = 180.0;

    private const BOTTOM = 280.0;

    /** x, width, header, align */
    private const COLUMNS = [[15, 8, 'No', 'left'], [23, 72, 'Uraian', 'left'], [95, 24, 'Qty', 'right'], [119, 28, 'Harga', 'right'], [147, 14, 'Disc', 'right'], [161, 34, 'Subtotal', 'right']];

    private DocumentPdfWriter $pdf;

    private float $y;

    public function render(SalesQuotation $q): string
    {
        $this->pdf = new DocumentPdfWriter(210, 297);
        $this->y = 15;
        $company = (array) config('stockwise.company');
        $this->write((string) ($company['name'] ?? 'PT SURYA INTI GAS'), 15, true);
        $contact = implode('  ·  ', array_filter([$company['phone'] ?? null, $company['email'] ?? null, $company['website'] ?? null]));
        foreach (array_filter([$company['address'] ?? null, $contact]) as $line) {
            $this->write((string) $line, 8.5);
        }
        $this->y += 2;
        $this->pdf->rule(self::LEFT, $this->y, self::WIDTH, 1.2);
        $this->y += 6;
        $this->write('SALES QUOTATION', 13, true);
        $this->y += 2;
        foreach ([
            'Nomor' => $q->label(), 'Tanggal' => $q->quotation_date?->format('d/m/Y'), 'Berlaku sampai' => $q->valid_until?->format('d/m/Y'),
            'Customer' => $q->customer_name, 'Contact person' => $q->contact_person, 'Alamat penagihan' => $q->billing_address, 'Alamat kirim' => $q->delivery_address,
            'Pengiriman' => SalesOrderService::deliveryText($q->delivery_method, $q->delivery_note), 'Syarat kirim' => $q->delivery_terms, 'Pembayaran' => $q->payment_terms,
            'Referensi RFQ' => $q->rfq_reference,
        ] as $label => $value) {
            if (filled($value)) {
                $this->pdf->text(self::LEFT, $this->y, 34, null, $label, 9, false, 'left');
                $this->write((string) $value, 9, false, 50, 145);
                $this->y += 0.8;
            }
        }

        $this->y += 4;
        $this->head();
        foreach (SalesRows::forDocument($q->rows()->get()) as $l) {
            if ($l['_skip']) {
                continue;
            }
            if ($l['_row']) {
                $this->heading($l);

                continue;
            }
            $show = fn (string $k) => in_array($k, $l['_hide'], true) ? null : $l[$k];
            $name = $this->pdf->lines((string) $l['description'], 70, 9, false);
            $note = filled($show('note')) ? $this->pdf->lines((string) $l['note'], 70, 8, false) : [];
            $height = count($name) * $this->step(9) + count($note) * $this->step(8) + 3;
            if ($this->y + $height > self::BOTTOM) {
                $this->page();
                $this->head();
            }
            $top = $this->y + 1.5;
            $cells = [(string) $l['no'], null, $show('qty') === null ? '' : trim(MrpQty::show($l['qty']).' '.$l['unit']), $show('price') === null ? '' : $this->rp($l['price']),
                (float) $show('discount') ? MrpQty::show($l['discount']).'%' : '', $show('amount') === null ? '' : $this->rp($l['amount'])];
            foreach (self::COLUMNS as $c => [$x, $w, , $align]) {
                if ($cells[$c] !== null) {
                    $this->pdf->text($x + 1, $top, $w - 2, null, $cells[$c], 9, false, $align);
                }
            }
            $this->pdf->text(24, $top, 70, null, implode("\n", $name), 9, false, 'left');
            $this->pdf->text(24, $top + count($name) * $this->step(9), 70, null, implode("\n", $note), 8, false, 'left');
            $this->y += $height;
            $this->pdf->rule(self::LEFT, $this->y, self::WIDTH, 0.3, 0.7);
        }

        $this->y += 2;
        $this->room(22);
        $ppn = (float) $q->ppn_rate;
        foreach ([['Subtotal', $q->subtotal, false], [$ppn ? 'PPN '.MrpQty::show($ppn).'%' : 'Tanpa PPN', $q->ppn_amount, false], ['Grand Total', $q->total, true]] as [$label, $amount, $bold]) {
            $this->pdf->text(119, $this->y, 40, null, $label, 9.5, $bold, 'right');
            $this->pdf->text(161, $this->y, 33, null, $this->rp($amount), 9.5, $bold, 'right');
            $this->y += 5;
        }
        foreach (['Terms & Condition' => $q->terms_conditions, 'Catatan' => $q->notes] as $label => $text) {
            if (filled($text)) {
                $this->y += 4;
                $this->room(12);
                $this->write($label, 9.5, true);
                $this->write((string) $text, 9);
            }
        }
        if (filled($q->sender_name)) {
            $this->y += 6;
            $this->room(16);
            $this->write('Hormat kami,', 9);
            $this->write((string) $q->sender_name, 9.5, true);
        }

        return $this->pdf->output();
    }

    /** a section or subsection with its total, or a note */
    private function heading(array $l): void
    {
        $group = $l['_row'] !== SalesRows::NOTE;
        $size = $l['_row'] === SalesRows::SECTION ? 10 : 9;
        $text = $this->pdf->lines((string) $l['description'], $group ? 140 : 170, $size, $group);
        $height = count($text) * $this->step($size) + 3;
        if ($this->y + $height + ($group ? 8 : 0) > self::BOTTOM) { // a title does not end a page
            $this->page();
            $this->head();
        }
        $this->pdf->text($group ? 16 : 24, $this->y + 1.5, $group ? 140 : 170, null, implode("\n", $text), $size, $group, 'left');
        if ($group && $l['group_amount'] !== null) {
            $this->pdf->text(162, $this->y + 1.5, 32, null, $this->rp($l['group_amount']), $size, true, 'right');
        }
        $this->y += $height;
        $this->pdf->rule(self::LEFT, $this->y, self::WIDTH, 0.3, 0.7);
    }

    private function head(): void
    {
        $this->pdf->rule(self::LEFT, $this->y, self::WIDTH, 0.8);
        foreach (self::COLUMNS as [$x, $w, $label, $align]) {
            $this->pdf->text($x + 1, $this->y + 1.5, $w - 2, null, $label, 9, true, $align);
        }
        $this->y += 7;
        $this->pdf->rule(self::LEFT, $this->y, self::WIDTH, 0.8);
    }

    /** wrapped text that goes on to the next page when this one is full */
    private function write(string $text, float $size, bool $bold = false, float $x = self::LEFT, float $w = self::WIDTH): void
    {
        foreach ($this->pdf->lines($text, $w, $size, $bold) as $line) {
            $this->room($this->step($size));
            $this->pdf->text($x, $this->y, $w, null, $line, $size, $bold, 'left');
            $this->y += $this->step($size);
        }
    }

    private function room(float $mm): void
    {
        if ($this->y + $mm > self::BOTTOM) {
            $this->page();
        }
    }

    private function page(): void
    {
        $this->pdf->newPage();
        $this->y = 15;
    }

    private function step(float $size): float
    {
        return $size * 1.15 * 25.4 / 72;
    }

    private function rp(mixed $n): string
    {
        return 'Rp '.number_format((float) $n, 2, ',', '.');
    }
}
