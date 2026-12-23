<?php

namespace App\Models;

use App\Support\SalesRows;
use App\Support\SchemaCache;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One version of a Sales Quotation (revision 0, 1, 2 … share the number). See SalesQuotationService.
 *
 *   DRAFT       Sales edits it
 *   WAITING     sent to the Direktur: locked
 *   REVISION    the Direktur asked for changes: Sales edits it again (it was never approved)
 *   APPROVED    prices and terms approved, frozen; sent to the customer; expired once valid_until has passed
 *   REJECTED    refused by the Direktur (a revision may follow)
 *   CONFIRMED   the customer's PO was checked and its Sales Order made
 *   SUPERSEDED  a later revision was approved
 *   CANCELLED
 */
class SalesQuotation extends Model
{
    public const STATUSES = ['DRAFT', 'WAITING', 'REVISION', 'APPROVED', 'REJECTED', 'CONFIRMED', 'SUPERSEDED', 'CANCELLED'];

    /** Sales may still change it */
    public const EDITABLE = ['DRAFT', 'REVISION'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        $casts = ['quotation_date' => 'date', 'valid_until' => 'date', 'po_date' => 'date'];
        foreach (['submitted', 'decided', 'approved', 'link_created', 'link_viewed', 'customer_responded', 'po_checked', 'confirmed', 'cancelled'] as $step) {
            $casts["{$step}_at"] = 'datetime';
        }

        return $casts;
    }

    /** Until migration 2026_11_28_100000 has run there are no quotations (and Sales Orders are made as before). */
    public static function ready(): bool
    {
        return SchemaCache::hasTable('sales_quotations');
    }

    /** our own companies a quotation is issued by */
    public const BUSINESS_UNITS = ['Surya Inti Gas'];

    /** Until migration 2026_12_14_100000 has run the form's new fields (business unit, contact, sections …) are not kept. */
    public static function formReady(): bool
    {
        return SchemaCache::hasColumn('sales_quotation_lines', 'section');
    }

    /** Until migration 2026_12_16_100000 has run the billing address is not kept. */
    public static function billingReady(): bool
    {
        return SchemaCache::hasColumn('sales_quotations', 'billing_address');
    }

    /** Until migration 2026_12_16_120000 has run the customer's email and WhatsApp number are not kept. */
    public static function contactReady(): bool
    {
        return SchemaCache::hasColumn('sales_quotations', 'customer_whatsapp');
    }

    public function label(): string
    {
        return $this->revision > 0 ? "{$this->number} Rev.{$this->revision}" : $this->number;
    }

    /** approved but past its validity: it may no longer be confirmed */
    public function isExpired(): bool
    {
        return $this->status === 'APPROVED' && $this->valid_until && $this->valid_until->toDateString() < now()->timezone('Asia/Jakarta')->toDateString();
    }

    /** the customer agreed to this version: by its answer, or by a PO that matches it (a PO that differs takes it back) */
    public function isAccepted(): bool
    {
        return $this->po_status === 'VERIFIED' || $this->status === 'CONFIRMED' || ($this->customer_response === 'ACCEPTED' && $this->po_status !== 'MISMATCH');
    }

    /** what the pages show: EXPIRED is read from the date (one the customer accepted in time does not expire) */
    public function displayStatus(): string
    {
        return $this->isClosed() ? 'CLOSED' : ($this->isExpired() && ! $this->isAccepted() ? 'EXPIRED' : $this->status);
    }

    /**
     * The Direktur and the customer both agreed: finished, its prices are in Sales Information and nothing changes it any
     * more (another price = a new quotation). Not a revision waiting to be applied to an order made from it before.
     */
    public function isClosed(): bool
    {
        return $this->status === 'APPROVED' && $this->isAccepted() && ! $this->sales_order_id;
    }

    public function rootId(): int
    {
        return (int) ($this->root_id ?: $this->id);
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function workshop(): BelongsTo
    {
        return $this->belongsTo(Workshop::class);
    }

    public function responsible(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responsible_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    /** the items that count (SalesRows) */
    public function lines(): HasMany
    {
        return SalesRows::counted($this->hasMany(SalesQuotationLine::class))->orderBy('sort')->orderBy('id');
    }

    /** everything on it in its order: also subsections, notes and optional items not selected */
    public function rows(): HasMany
    {
        return $this->hasMany(SalesQuotationLine::class)->orderBy('sort')->orderBy('id');
    }
}
