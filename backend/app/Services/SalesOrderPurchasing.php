<?php

namespace App\Services;

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What of a Sales Order was not in stock and is being bought: per item the document it is in now, from the Draft PR to the receipt. */
class SalesOrderPurchasing
{
    /**
     * step: PR (draft or waiting for approval), PO (approved, until the goods are in), DONE (received), REJECTED.
     *
     * @return list<array{item:string, number:string, step:string, stage:string}>
     */
    public function of(int $orderId): array
    {
        $rows = DB::table('warehouse_gate_links as g')->join('item_request_lines as i', 'i.item_request_id', '=', 'g.item_request_id')
            ->join('ppb_draft_lines as l', 'l.item_request_line_id', '=', 'i.id')->join('ppb_drafts as d', 'd.id', '=', 'l.ppb_draft_id')->leftJoin('ppb as p', 'p.id', '=', 'l.ppb_id')
            ->where(['g.owner_type' => SalesOrderService::OWNER, 'g.owner_id' => $orderId])->where('d.status', '!=', 'DIBATALKAN')->whereNull('i.closed_at')
            // bought again after a rejection: the last one counts
            ->orderBy('l.id')->get(['i.id', 'i.deskripsi_barang', 'd.number', 'l.ppb_id', 'p.no_ppb'])->keyBy('id');
        if ($rows->isEmpty()) {
            return [];
        }
        $approval = PpbApprovalService::statusFor($rows->pluck('no_ppb'));
        $orders = DB::table('purchase_order_items as i')->join('purchase_orders as o', 'o.id', '=', 'i.purchase_order_id')
            ->whereIn('i.approved_ppb_id', $rows->pluck('ppb_id')->filter())
            ->whereNotIn('o.status', ['CANCELLED', PpbApprovalService::WAITING]) // "Menunggu PO" is not a PO yet
            ->orderBy('i.id')->get(['i.approved_ppb_id', 'o.number', 'o.status', 'i.qty', 'i.qty_received'])->groupBy('approved_ppb_id');

        return $rows->map(fn ($r) => ['item' => (string) $r->deskripsi_barang] + $this->where($r, $approval[$r->no_ppb]['status'] ?? null, $orders->get($r->ppb_id, collect())))->values()->all();
    }

    /** @return array{number:string, step:string, stage:string} */
    private function where(object $r, ?string $approval, Collection $po): array
    {
        $at = fn (string $number, string $step, string $stage) => compact('number', 'step', 'stage');
        if ($po->isNotEmpty()) {
            $got = (float) $po->sum('qty_received');
            $last = $po->last();

            return match (true) {
                $got >= (float) $po->sum('qty') - 0.0001 => $at($last->number, 'DONE', 'Goods received'),
                $got > 0 => $at($last->number, 'PO', 'Partly received'),
                in_array($last->status, ['APPROVED', 'SENT', 'DIBELI'], true) => $at($last->number, 'PO', 'Waiting for the goods'),
                default => $at($last->number, 'PO', 'Waiting for PO approval'),
            };
        }
        if (! $r->ppb_id) {
            return $at($r->number, 'PR', 'Draft PR');
        }

        return match ($approval) {
            'DITOLAK' => $at($r->no_ppb, 'REJECTED', 'PR rejected'),
            'DIKEMBALIKAN' => $at($r->no_ppb, 'PR', 'PR returned for changes'),
            'MENUNGGU' => $at($r->no_ppb, 'PR', 'Waiting for the Manager'),
            'MENUNGGU_DIREKTUR' => $at($r->no_ppb, 'PR', 'Waiting for the Direktur'),
            default => $at($r->no_ppb, 'PO', 'PR approved, PO not made yet'),
        };
    }
}
