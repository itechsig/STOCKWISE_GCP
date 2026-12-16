<?php

namespace App\Services;

use App\Models\SalesQuotation;
use App\Models\User;
use App\Services\Export\SalesQuotationPdf;
use App\Services\Notifications\NotificationDispatcher;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Validation\ValidationException;

/**
 * An approved quotation to its customer:
 *   email     by itself once the Direktur approved it (the link and the PDF), and again when Sales asks
 *   WhatsApp  a message ready to send, opened by Sales: whether it was really sent is not known here
 * Nothing here can undo the approval. What happened is kept in the quotation's activity (EMAIL_SENT, EMAIL_FAILED,
 * WHATSAPP_OPENED).
 */
class SalesQuotationSender
{
    public const ACTIONS = ['EMAIL_SENT', 'EMAIL_FAILED', 'WHATSAPP_OPENED'];

    public function __construct(private readonly SalesQuotationService $quotations) {}

    /** Why this server sends no email to customers (null = it does). */
    public static function emailBlocked(): ?string
    {
        if (! PurchaseOrderShareService::mailReady()) {
            return 'Akun email pengirim belum dipasang di server ini.';
        }

        return self::publicAddress() ? null : 'Alamat server ini hanya bisa dibuka dari jaringan kantor, jadi customer tidak bisa membuka link-nya.';
    }

    /** Can someone outside the office open this server's address? */
    public static function publicAddress(): bool
    {
        $host = (string) parse_url(self::base(), PHP_URL_HOST);
        if (filter_var($host, FILTER_VALIDATE_IP)) {
            return filter_var($host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) !== false;
        }

        return str_contains($host, '.') && ! str_ends_with($host, '.local');
    }

    /** After the approval. Never throws: the approval stands whatever happens here. */
    public function afterApproval(SalesQuotation $q, User $approver): void
    {
        if (! SalesQuotation::contactReady()) {
            return;
        }
        if (! $q->customer_email) {
            if (! $q->customer_whatsapp) {
                $this->tellSales($q, 'belum dikirim ke customer', 'Email dan nomor WA customer kosong. Isi di halaman quotation, lalu kirim.');
            }

            return;
        }
        if (self::emailBlocked() !== null) {
            return; // the quotation's page says so
        }
        rescue(fn () => $this->email($q, $approver, $q->customer_email, true));
    }

    /** Email it (the PDF attached). @return bool sent */
    public function email(SalesQuotation $q, User $user, string $to, bool $auto = false): bool
    {
        $to = trim($to);
        $this->check($q);
        if (! filter_var($to, FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['to' => 'Alamat email tidak valid.']);
        }
        if ($why = self::emailBlocked()) {
            throw ValidationException::withMessages(['to' => $why]);
        }
        $link = $this->linkUrl($q, $user);
        try {
            $pdf = app(SalesQuotationPdf::class)->render($q);
            $file = preg_replace('/[^A-Za-z0-9._-]+/', '-', $q->label()).'.pdf';
            $reply = $q->responsible?->email;
            Mail::raw($this->message($q, $link), function ($m) use ($q, $to, $pdf, $file, $reply) {
                $m->to($to)->subject("Sales Quotation {$q->label()} - ".config('stockwise.company.name'))->attachData($pdf, $file, ['mime' => 'application/pdf']);
                // the accounts made here end in .local: no one can answer to those
                if ($reply && filter_var($reply, FILTER_VALIDATE_EMAIL) && ! str_ends_with(strtolower($reply), '.local')) {
                    $m->replyTo($reply, $q->responsible->name);
                }
            });
        } catch (\Throwable $e) {
            report($e); // the details (host, account) stay in the server's log
            $this->log($q, 'EMAIL_FAILED', $auto ? null : $user, $to, $auto);
            $this->tellSales($q, 'email ke customer gagal', "Tidak terkirim ke {$to}. Periksa alamatnya, lalu kirim ulang dari halaman quotation.");

            return false;
        }
        $this->keep($q, ['customer_email' => $to]);
        $this->log($q, 'EMAIL_SENT', $auto ? null : $user, $to, $auto);

        return true;
    }

    /** @return string the wa.me address that opens WhatsApp with the message */
    public function whatsapp(SalesQuotation $q, User $user, string $to): string
    {
        $this->check($q);
        $phone = PurchaseOrderShareService::waNumber($to);
        if ($phone === null) {
            throw ValidationException::withMessages(['to' => 'Nomor WhatsApp tidak valid (mis. 0812… atau +62812…).']);
        }
        $text = $this->message($q, $this->linkUrl($q, $user));
        $this->keep($q, ['customer_whatsapp' => trim($to)]);
        $this->log($q, 'WHATSAPP_OPENED', $user, $phone, false);

        return 'https://wa.me/'.$phone.'?text='.rawurlencode($text);
    }

    /** May this version go to the customer now? */
    public function sendable(SalesQuotation $q): bool
    {
        return SalesQuotation::contactReady() && $q->status === 'APPROVED' && ! $q->isExpired() && ! $this->quotations->openRevision($q);
    }

    private function check(SalesQuotation $q): void
    {
        if (! $this->sendable($q)) {
            throw ValidationException::withMessages(['status' => 'Hanya quotation yang disetujui Direktur dan masih berlaku yang dikirim ke customer.']);
        }
    }

    private function linkUrl(SalesQuotation $q, User $user): string
    {
        $this->quotations->link($q, $user);

        return self::base().'/quotation/'.SalesQuotation::whereKey($q->rootId())->value('link_token');
    }

    private static function base(): string
    {
        return rtrim((string) (config('stockwise.share_url') ?: config('app.url')), '/');
    }

    private function message(SalesQuotation $q, string $link): string
    {
        $to = $q->contact_person ? "Bapak/Ibu {$q->contact_person}\n{$q->customer_name}" : $q->customer_name;

        return "Yth. {$to},\n\nBerikut Sales Quotation {$q->label()} dari PT Surya Inti Gas, berlaku sampai {$q->valid_until?->format('d/m/Y')}.\n\n"
            ."Lihat dan jawab quotation (terima, minta perubahan, atau tolak) di sini:\n{$link}\n\nTerima kasih."
            .($q->sender_name ? "\n{$q->sender_name}" : '');
    }

    /** where to send it is not part of what was approved: it may be corrected afterwards */
    private function keep(SalesQuotation $q, array $contact): void
    {
        SalesQuotation::whereKey($q->id)->update($contact);
    }

    private function log(SalesQuotation $q, string $action, ?User $user, string $to, bool $auto): void
    {
        DB::table('sales_quotation_events')->insert(['sales_quotation_id' => $q->id, 'action' => $action, 'note' => $to.($auto ? ' (otomatis)' : ''), 'user_id' => $user?->id, 'created_at' => now()]);
    }

    private function tellSales(SalesQuotation $q, string $what, string $body): void
    {
        rescue(fn () => NotificationDispatcher::toUser($q->responsible_id, 'sales', 'warning', "{$q->label()}: {$what}", $body, "/sales-quotations/{$q->id}"), null, false);
    }
}
