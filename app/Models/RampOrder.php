<?php

namespace App\Models;

use App\Ledger\Money;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A personal payment: collect from the payer's M-PESA, pay the recipient. States and every transition live in
 * App\Ramp\RampOrders; this model only describes the order.
 *
 * quoted → collecting → paying → paid
 *                    ↘ failed            ↘ refunding → refunded  (or refund_failed: ops)
 * quoted → expired
 * Wallet-funded orders skip collecting (quoted → paying); top-ups (destination_type "wallet") end at paid once collected.
 */
class RampOrder extends Model
{
    public const FINAL = ['paid', 'failed', 'refunded', 'expired', 'refund_failed', 'reversed', 'rejected'];   // rejected: stopped by an AML check, nothing moved   // reversed: test money undone in the ledger, hidden from the customer

    protected $guarded = ['id'];

    protected $casts = [
        'destination' => 'array',
        'timeline' => 'array',
        'amount' => 'integer',
        'fee' => 'integer',
        'excise' => 'integer',
        'rounding' => 'integer',
        'total' => 'integer',
        'quote_expires_at' => 'datetime',
    ];

    /**
     * When a payment changes state, tell the customer after the transaction commits: an SMS for the prompt and the
     * result (CustomerMessages), and the emailed receipt when it finishes big enough (Receipt).
     */
    /** Bookkeeping keys kept on destination that are not part of where the money goes. */
    public const META_KEYS = ['ref', 'paid_by', 'pay_request', 'onward', 'onward_failure'];

    protected static function booted(): void
    {
        static::creating(function (RampOrder $o) {
            if (! isset(($o->destination ?? [])['ref'])) {
                $o->destination = ($o->destination ?? []) + ['ref' => \App\Support\SharetReference::next()];   // its Sharet reference (SHUK…)
            }
        });
        static::saved(function (RampOrder $o) {
            if (! $o->wasRecentlyCreated && ! $o->wasChanged('status')) {
                return;
            }
            \App\Support\Funnel::fromOrder($o); // first money in / out, for the onboarding funnel
            \App\Support\Payees::recordPaid($o);   // a saved payee counts it (times paid, last amount)
            // SMS, receipt email and referral cashback run on the queue once the payment is committed, never inside the
            // request or the rail's callback that finished it (an SMS can take 15 s). One job per status change.
            $id = $o->id;
            $status = $o->status;
            dispatch(function () use ($id, $status) {
                $fresh = RampOrder::find($id);
                if (! $fresh || $fresh->status !== $status) {
                    return;   // moved on since: the newer status has its own job
                }
                \App\Support\CustomerMessages::order($fresh);
                if (in_array($fresh->status, ['paid', 'refunded'], true)) {
                    \App\Support\Receipt::notify($fresh);
                }
                $fresh->status === 'paid' && \App\Referrals\Referrals::earn($fresh);   // the inviter's 50% of Sharet's markup
                $fresh->status === 'paid' && \App\Budgets\Budgets::afterPaid($fresh);   // round-ups into Savings, budget alerts
            })->afterCommit();
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function final(): bool
    {
        return in_array($this->status, self::FINAL, true);
    }

    public function recipient(): string
    {
        $d = $this->destination;

        return match ($this->destination_type) {
            'phone' => 'M-PESA '.($d['phone'] ?? ''),
            'paybill' => 'Paybill '.($d['paybill'] ?? '').' · account '.($d['account'] ?? ''),
            'till' => 'Till '.($d['till'] ?? ''),
            'bank' => (config('pricing.banks.'.($d['bank'] ?? '')) ?? 'Bank').' · '.($d['account'] ?? ''),
            'wallet' => 'Your Sharet wallet',
            'sharet' => '@'.($d['handle'] ?? '').' · '.($d['name'] ?? ''),
            default => '—',
        };
    }

    public function statusLabel(): array
    {
        return match ($this->status) {
            'quoted' => ['Quote', 'neutral'],
            'collecting' => ['Waiting for M-PESA PIN', 'warning'],
            'paying' => ['Sending', 'info'],
            'paid' => [$this->destination_type === 'wallet' ? 'Added to wallet' : 'Paid', 'success'],
            'failed' => ['Not paid', 'error'],
            'refunding' => ['Refunding', 'warning'],
            'refunded' => ['Refunded', 'neutral'],
            'refund_failed' => ['Refund needs attention', 'error'],
            'expired' => ['Quote expired', 'neutral'],
            'reversed' => ['Reversed', 'neutral'],
            'held' => ['Being checked', 'warning'],
            'rejected' => ['Stopped by Sharet', 'error'],
            default => [ucfirst($this->status), 'neutral'],
        };
    }

    /** A standard icon for a progress step, from what it says (works for steps saved before icons existed). */
    public static function stepIcon(string $text): string
    {
        return match (true) {
            (bool) preg_match('/^(Could not|Not paid|Refund could not)/', $text) => 'x-circle',
            (bool) preg_match('/expired/i', $text) => 'clock',
            (bool) preg_match('/(Refund|back in your wallet)/', $text) => 'arrow-uturn-left',
            (bool) preg_match('/^(Received by|Added to your wallet|Paid by)/', $text) => 'check-circle',
            (bool) preg_match('/prompt sent/', $text) => 'device-phone-mobile',
            (bool) preg_match('/^(Taken from your wallet|Sent from your wallet|Sending)/', $text) => 'paper-airplane',
            default => 'document-text', // quote ready, adding money
        };
    }

    /** The code to quote: the M-PESA receipt of the money that arrived, else Sharet's own reference. */
    public function reference(): string
    {
        return $this->networkReference()['ref'] ?? $this->sharetReference();
    }

    public function collectRequest(): BelongsTo
    {
        return $this->belongsTo(RailRequest::class, 'collect_request_id');
    }

    public function payoutRequest(): BelongsTo
    {
        return $this->belongsTo(RailRequest::class, 'payout_request_id');
    }

    /**
     * The network's own reference for this payment (the M-PESA receipt, the bank's or the card's) and the network's
     * name, or null. Never the rail's internal id (a Cloud9 deposit or payout id): that one is for staff only
     * (Payment rails › Activity), so customers only ever see Sharet's reference and the network's.
     *
     * @return array{ref: string, network: string}|null
     */
    public function networkReference(): ?array
    {
        $req = $this->destination_type === 'wallet' ? $this->collectRequest : $this->payoutRequest;   // eager-loaded by lists
        if (! $req || blank($req->receipt) || $req->receipt === $req->provider_reference) {
            return null;
        }

        return ['ref' => (string) $req->receipt, 'network' => (string) ($req->meta['network'] ?? 'M-PESA')];
    }

    /**
     * What M-PESA told us about this order's collection, from the Safaricom callback kept on the rail request
     * (DarajaCallbackController stores every body). Sharet-internal: shown to the payer and staff, never to the payee.
     */
    public function mpesaPayload(): ?array
    {
        $req = $this->collectRequest;
        if (! $req || $req->rail === 'simulator') {
            return null;
        }
        $cb = collect($req->meta['callbacks'] ?? [])->last()['body'] ?? null;
        $items = collect($cb['CallbackMetadata']['Item'] ?? [])->pluck('Value', 'Name');

        return [
            'receipt' => $items->get('MpesaReceiptNumber') ?? $req->receipt,
            'amount' => $items->get('Amount'),
            'phone' => (string) ($items->get('PhoneNumber') ?? $this->payer_phone),
            'transaction_date' => $items->get('TransactionDate'),
            'result_code' => $cb['ResultCode'] ?? null,
            'result_desc' => $cb['ResultDesc'] ?? null,
            'checkout_request_id' => $cb['CheckoutRequestID'] ?? $req->provider_reference,
            'merchant_request_id' => $cb['MerchantRequestID'] ?? null,
            'raw' => $cb,
        ];
    }

    public function sharetReference(): string
    {
        if (is_string($ref = $this->destination['ref'] ?? null) && str_starts_with($ref, 'SH')) {
            return $ref;   // SHUK… (orders since Nov 2026; one paying a payment request carries the request's)
        }

        return 'SH'.strtoupper(substr(str_replace('-', '', $this->uuid), 0, 8));
    }

    /**
     * The receipt, one definition for the panel, the PDF and the email: recipient, account, bank or network,
     * transaction ID, date and the money. As $viewer sees it (a recipient never sees the sender's number).
     *
     * @return array<string, string>
     */
    public function receipt(?User $viewer = null): array
    {
        if ($this->paidBy($viewer)) {
            $p = $this->present($viewer);

            return array_filter([
                'Recipient' => $this->user?->name,
                'Account ID' => $this->user?->sharet_id,
                'Bank' => 'Sharet wallet',
                'From' => $p['from'],
                'Transaction ID' => $this->sharetReference(),
                'M-PESA receipt' => $this->reference(),
                'Sharet reference' => $this->sharetReference(),
                'Date' => $this->created_at?->timezone('Africa/Nairobi')->format('j M Y, H:i'),
                'Amount' => 'KES '.Money::format($this->amount),
                'Total' => 'KES '.Money::format($this->total),
                'Status' => $p['state']['label'],
                'Note' => $this->note,
            ], fn ($v) => filled($v));
        }

        $d = $this->destination;
        $p = $this->present($viewer);
        $bank = config('pricing.banks.'.($d['bank'] ?? ''));

        return array_filter([
            'Recipient' => match ($this->destination_type) {
                'sharet' => ($d['name'] ?? '').' (@'.($d['handle'] ?? '').')',
                'wallet' => 'Your Sharet wallet',
                'phone' => 'M-PESA '.($d['phone'] ?? ''),
                'paybill' => 'Paybill '.($d['paybill'] ?? ''),
                'till' => 'Till '.($d['till'] ?? ''),
                'bank' => $bank ?? 'Bank',
                default => $this->recipient(),
            },
            'Account ID' => match ($this->destination_type) {
                'sharet' => '@'.($d['handle'] ?? ''),
                'wallet' => '@'.($this->sender?->handle ?? ''),
                'phone' => $d['phone'] ?? null,
                'paybill' => $d['account'] ?? null,
                'till' => $d['till'] ?? null,
                'bank' => $d['account'] ?? null,
                default => null,
            },
            'Bank' => match ($this->destination_type) {
                'bank' => $bank ?? 'Bank',
                'sharet', 'wallet' => 'Sharet wallet',
                default => 'M-PESA (Safaricom)',
            },
            // A top-up the customer paid a payment charge on (money in through a partner): what was paid and what was kept
            'Paid in' => $this->destination_type === 'wallet' && $this->fee ? 'KES '.Money::format($this->total) : null,
            'Payment charge' => $this->destination_type === 'wallet' && $this->fee ? 'KES '.Money::format($this->fee) : null,
            'From' => $p['from'],
            'Transaction ID' => $this->reference(),
            'Sharet reference' => $this->sharetReference(),
            'Date' => $this->created_at?->timezone('Africa/Nairobi')->format('j M Y, H:i'),
            'Amount' => 'KES '.Money::format($this->amount),
            'Fee and duty' => $p['incoming'] || $this->destination_type === 'wallet' ? null : 'KES '.Money::format($this->fee + $this->excise + $this->rounding),
            'Total' => $p['incoming'] ? null : 'KES '.Money::format($this->total),
            'Status' => $p['state']['label'],
            'Note' => $this->note,
        ], fn ($v) => filled($v));
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'user_id');
    }

    /**
     * $viewer paid this order by M-PESA straight to the business, signed in on its pay page (destination.paid_by): the
     * order is the business's collection, but it belongs in the payer's history too. Display only: the money never
     * touched the payer's wallet, so no ledger entry is theirs.
     */
    public function paidBy(?User $viewer): bool
    {
        return $viewer && (int) ($this->destination['paid_by'] ?? 0) === $viewer->id && $this->user_id !== $viewer->id;
    }

    /** As $viewer sees it: the recipient of a transfer sees where it came from, not the sender's number. */
    public function present(?User $viewer = null): array
    {
        if ($this->paidBy($viewer)) {
            return $this->presentForPayer($viewer);
        }

        [$label, $tone] = $this->statusLabel();
        $incoming = $viewer && $this->recipient_user_id === $viewer->id;

        return [
            'id' => $this->id,
            'uuid' => $this->uuid,
            'recipient' => $incoming ? 'From @'.($this->sender?->handle ?? 'sharet').' · '.$this->sender?->name : $this->recipient(),
            // where the money came from and went, for one-line lists and receipts
            'from' => match (true) {
                $incoming => '@'.($this->sender?->handle ?? 'sharet'),
                $this->funding === 'wallet' => 'Your wallet',
                default => 'M-PESA '.$this->payer_phone,
            },
            'to' => $incoming || $this->destination_type === 'wallet' ? 'Your wallet' : $this->recipient(),
            'incoming' => $incoming,
            'note' => $this->note,
            'tag' => $this->tag, 'category' => $this->category, 'for' => $this->user_id ? \App\Support\Payees::forLabel($this->user_id, $this->for_company_id) : null,
            'taggable' => ! $incoming && $this->user_id !== null && in_array($this->destination_type, \App\Support\Payees::TYPES, true),
            'amount' => Money::format($this->amount),
            'fee' => Money::format($this->fee),
            'excise' => Money::format($this->excise),
            'rounding' => Money::format($this->rounding),
            'total' => Money::format($this->total),
            'status' => $this->status,
            'state' => ['label' => $label, 'tone' => $tone],
            'final' => $this->final(),
            'failure' => $this->failure,
            'payer' => $incoming ? null : $this->payer_phone,
            'funding' => $this->funding,
            'top_up' => $this->destination_type === 'wallet',
            'transfer' => $this->destination_type === 'sharet',
            'withdrawal' => $this->funding === 'wallet' && $this->destination_type === 'phone' && $this->destination['phone'] === $this->payer_phone,
            'in' => $in = $incoming || $this->destination_type === 'wallet',
            'signed' => ($in ? '+' : '−').Money::format($in ? $this->amount : $this->total),
            // colour of the amount: in (green), out (red), pending (amber, still moving), none (failed, refunded, expired)
            'flow' => match (true) {
                in_array($this->status, ['failed', 'refunded', 'expired', 'quoted', 'reversed', 'rejected'], true) => 'none',
                ! $this->final() => 'pending',
                default => $in ? 'in' : 'out',
            },
            'title' => match (true) {
                $incoming => 'From @'.($this->sender?->handle ?? 'sharet'),
                $this->destination_type === 'wallet' => 'Added from M-PESA',
                $this->funding === 'wallet' && $this->destination_type === 'phone' && $this->destination['phone'] === $this->payer_phone => 'Withdrawn to M-PESA',
                default => $this->recipient(),
            },
            // heroicon (outline) for the list and receipt, one per kind of payment
            'icon' => $incoming ? 'arrow-down-left' : match ($this->destination_type) {
                'wallet' => 'arrow-down-tray', 'sharet' => 'at-symbol', 'paybill' => 'building-office', 'till' => 'shopping-bag',
                'bank' => 'building-library', default => $this->funding === 'wallet' && ($this->destination['phone'] ?? null) === $this->payer_phone ? 'banknotes' : 'device-phone-mobile',
            },
            'quote_expires_at' => $this->quote_expires_at?->toIso8601String(),
            'timeline' => array_map(fn ($e) => $e + ['icon' => self::stepIcon($e['text'])], $this->timeline ?? []),
            'date' => $this->created_at?->timezone('Africa/Nairobi')->format('j M Y, H:i'),
            'url' => route('pay.show', $this->uuid),
            'sharet_ref' => $this->sharetReference(),                    // SHUK… (Home's payments table)
            'network_ref' => $this->networkReference()['ref'] ?? null,   // the M-PESA or bank reference, once there is one
            'sandbox' => $this->rail === 'simulator',
        ];
    }

    /** The payer's view of a business's M-PESA collection they paid (see paidBy): out of their M-PESA, not their wallet. */
    private function presentForPayer(User $viewer): array
    {
        $base = $this->present();   // the business's view, then overridden
        $to = $this->user?->name ?? 'a business';

        return array_merge($base, [
            'recipient' => $to, 'from' => 'M-PESA '.$this->payer_phone, 'to' => $to, 'incoming' => false,
            'top_up' => false, 'transfer' => false, 'withdrawal' => false, 'in' => false,
            'signed' => '−'.Money::format($this->amount),
            'flow' => $base['flow'] === 'in' ? 'out' : $base['flow'],
            'title' => 'Paid '.$to,
            'icon' => 'device-phone-mobile',
            'paid_direct' => true,
            'transaction_id' => $this->sharetReference(),
            'mpesa' => ($m = $this->mpesaPayload()) ? collect($m)->only(['receipt', 'phone', 'transaction_date'])->all() : null,
            'timeline' => array_values(array_map(fn ($e) => str_starts_with($e['text'], 'Added to your wallet') ? ['text' => 'Paid to '.$to.' · M-PESA'.(str_contains($e['text'], 'M-PESA') ? substr($e['text'], strrpos($e['text'], 'M-PESA') + 6) : '')] + $e : $e, $base['timeline'])),
        ]);
    }
}
