<?php

namespace App\Integrations;

use App\Integrations\Contracts\PaymentRail;
use App\Ledger\LedgerException;

/** Finds the adapter for a rail name (config/rails.php) and the ledger accounts that mirror its money. */
class Rails
{
    public function default(): string
    {
        return config('rails.default');
    }

    /**
     * The rail for this person's collections (M-PESA prompts). The switch (System › Payment rails) decides when it has a
     * route for collections and the person is in its audience; otherwise config rails.collect for the test list, else the default.
     */
    public function collecting(?\App\Models\User $user = null): string
    {
        return $this->routed(self::collectMovement($user), $user)
            ?? ($this->cloud9() ? 'cloud9' : (config('rails.collect') && $this->isNamed($user) ? config('rails.collect') : $this->default()));
    }

    /** The rail that pays out for this person, by where the money goes (phone, paybill, till, bank; business wallets: settlement). */
    public function paying(?\App\Models\User $user = null, string $destinationType = 'phone'): string
    {
        return $this->routed(self::movement($user, $destinationType), $user)
            ?? ($this->cloud9() ? 'cloud9' : (config('rails.payout') && $this->isNamed($user) ? config('rails.payout') : $this->default()));
    }

    /**
     * Cloud9 is the default rail for every payment once it is connected (you decided, 21 Nov); the M-PESA paybill
     * takes over only when Cloud9 refuses (downtime). A route approved on Payment rails still wins. RAIL_PREFER_CLOUD9=false turns it off.
     */
    public function cloud9(): bool
    {
        return (bool) config('rails.prefer_cloud9') && filled(\App\Services\Integrations::credentials('cloud9')['api_key'] ?? null);
    }

    /**
     * Money in: personal wallets and business wallets each have their own route on Payment rails, so personal top-ups can
     * run on one rail (e.g. Sharet's own paybill) while shop sales and payment requests run on another (Cloud9). A
     * business never inherits the personal route: with no business route it follows the default.
     */
    public static function collectMovement(?\App\Models\User $user): string
    {
        return $user?->is_business_wallet ? 'collect_business' : 'collect';
    }

    /** Which kind of payment (RailRoute::MOVEMENTS) a payout is. */
    public static function movement(?\App\Models\User $user, string $destinationType): string
    {
        return match (true) {
            (bool) $user?->is_business_wallet => 'settlement',
            in_array($destinationType, ['paybill', 'till'], true) => 'payout_b2b',
            $destinationType === 'bank' => 'payout_bank',
            default => 'payout_phone',
        };
    }

    /** The other rail to try when the primary refuses before accepting, if the switch has one for this request. */
    public function fallbackFor(\App\Models\RailRequest $request, ?\App\Models\User $user): ?string
    {
        $movement = $request->kind === 'collect' ? self::collectMovement($user) : self::movement($user, $request->meta['destination_type'] ?? 'phone');
        $route = \App\Models\RailRoute::for($movement);
        if ($route && $route->fallback && $route->fallback !== $request->rail && $route->rail === $request->rail
            && ($route->audience === 'everyone' || $this->isNamed($user))) {
            return $route->fallback;
        }

        // The default when Cloud9 is down: Sharet's own M-PESA paybill, for money in (an M-PESA prompt; not a card: M-PESA
        // has none) and for money out (B2C/B2B, when the paybill can pay out and has float)
        $default = config($request->kind === 'collect' ? 'rails.collect_fallback' : 'rails.payout_fallback');
        if ($request->rail === 'cloud9' && $default && $default !== 'cloud9' && self::backupOn($request->kind === 'collect' ? 'in' : 'out')
            && ! in_array($request->meta['method'] ?? null, ['card', 'account_number'], true)
            && ($default !== 'daraja' || self::paybillReady($request->kind))) {
            return $default;
        }

        return null;
    }

    /**
     * The sys admin's switches on Payment rails: Sharet's paybill as Cloud9's backup, for money in (on by default: it
     * receives automatically when Cloud9 fails) and money out (off by default, you decided 1 Dec, until there is one
     * account with Safaricom).
     */
    public static function backupOn(string $direction = 'in'): bool
    {
        return (bool) \App\Models\System::settings()->setting('rails.backup_'.$direction, $direction === 'in');
    }

    /** Money paid straight to Sharet's paybill (C2B) credited automatically: paused until switched on (you decided, 1 Dec). */
    public static function c2bOn(): bool
    {
        return (bool) \App\Models\System::settings()->setting('rails.c2b', false);
    }

    /** Whether Sharet's paybill can take this kind of payment: money in needs its keys, money out also the initiator and credential. */
    public static function paybillReady(string $kind): bool
    {
        [$row] = \App\Services\Integrations::mpesa();
        $c = (array) ($row?->credentials ?? []);

        return $row && ($kind === 'collect' || (filled($c['initiator_name'] ?? null) && filled($c['security_credential'] ?? null)));
    }

    private function routed(string $movement, ?\App\Models\User $user): ?string
    {
        $route = \App\Models\RailRoute::for($movement);

        return $route && ($route->audience === 'everyone' || $this->isNamed($user)) ? $route->rail : null;
    }

    /** Whether a person is on the test list (RAIL_COLLECT_ONLY_FOR), or the list is empty (everyone). */
    public function named(?\App\Models\User $user): bool
    {
        return $this->isNamed($user);
    }

    private function isNamed(?\App\Models\User $user): bool
    {
        $only = array_map('strtolower', config('rails.collect_only_for'));
        if (empty($only) || ! $user) {
            return empty($only);
        }
        if (in_array(strtolower($user->email), $only, true)) {
            return true;
        }

        // A business wallet can't sign in and has a made-up email: it is named when one of its people is.
        return $user->is_business_wallet && $user->company_id
            && \App\Models\User::where('company_id', $user->company_id)->where('is_business_wallet', false)->get(['email'])
                ->contains(fn ($u) => in_array(strtolower($u->email), $only, true));
    }

    public function for(?string $name = null): PaymentRail
    {
        $name ??= $this->default();
        $class = config("rails.adapters.{$name}") ?? throw new \RuntimeException("Payment rail {$name} is not integrated yet.");
        if ($name === 'simulator' && app()->isProduction() && ! config('rails.simulator.allow_in_production')) {
            throw new \RuntimeException('The payment simulator is switched off in production. Set RAIL_DEFAULT to a real rail.');
        }

        return app($class);
    }

    /** Ledger account code where this rail's collections land ('collect') or payouts leave from ('payout'). */
    public function account(string $rail, string $kind): string
    {
        return config("rails.accounts.{$rail}.{$kind}") ?? throw LedgerException::make('unknown_account', "No ledger account for {$rail} {$kind}.");
    }
}
