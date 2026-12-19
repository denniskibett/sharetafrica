<?php

/*
| Personal payment pricing and limits. Amounts in cents.
| Revenue-share tariff: the fee is what Safaricom charges for the amount band (M-PESA send-money tariff) plus our
| markup (markup_bp of that charge). Up to 100.00 is free, as on M-PESA. Excise duty (15%) applies to our markup;
| Safaricom's charge already carries its own. The customer pays whole shillings: leftover cents go to 4900 Rounding.
| CHECK the bands against Safaricom's current tariff sheet (and Cashia's / the Daraja B2C rate) before going live.
| Wallet-to-wallet transfers and adding money are free.
*/

return [
    // [up to amount, Safaricom charge], cents, ascending; above the last band the last charge applies
    'safaricom_bands' => [
        [10_000, 0],          //      1 –    100: free
        [50_000, 700],        //    101 –    500
        [100_000, 1_300],     //    501 –  1,000
        [150_000, 2_300],     //  1,001 –  1,500
        [250_000, 3_300],     //  1,501 –  2,500
        [350_000, 5_300],     //  2,501 –  3,500
        [500_000, 5_700],     //  3,501 –  5,000
        [750_000, 7_800],     //  5,001 –  7,500
        [1_000_000, 9_000],   //  7,501 – 10,000
        [1_500_000, 10_000],  // 10,001 – 15,000
        [2_000_000, 10_500],  // 15,001 – 20,000
        [25_000_000, 10_800], // 20,001 – 250,000
    ],
    'markup_bp' => 2000,      // (old: 20% of Safaricom's charge; replaced by sharet_markup below, kept for reference)
    // Sharet's markup on every money movement (you decided, 22 Nov): the partner's own charge (Cloud9's, or Safaricom's on
    // our paybill) plus this, kept by Sharet (4100, excise set aside). Money in: taken from what arrives. Money out: added
    // to the fee. Businesses: less their volume discount (business tariff). Up to free_up_to is free; Sharet ↔ Sharet is free.
    // Sharet's markup: 0.5%, at least KES 1, nothing up to KES 100, and at most KES 100 a payment (you decided, 2 Dec, "for
    // now, change later": SHARET_MARKUP_MAX in cents; 0 = no cap) so large payments stay cheap next to Cloud9's own charge
    'sharet_markup' => ['bp' => 50, 'min' => 100, 'free_up_to' => 10_000, 'max' => (int) env('SHARET_MARKUP_MAX', 10_000), 'money_in_rails' => ['cloud9', 'daraja']],
    'excise_bp' => 1500,      // 15% of our markup
    // A personal card top-up lands in full; card-funded money pays this when it leaves Sharet (you decided, 19 Dec)
    'card_exit_bp' => 50,
    'receipt_email_min' => (int) env('RECEIPT_EMAIL_MIN', 100_000), // finished payments from KES 1,000.00 get an emailed receipt (PDF attached)
    'min_amount' => 1000,     // 10.00
    'quote_minutes' => 10,

    // by KYC level (App\Support\Kyc): per payment and per day, cents
    'limits' => [
        'none' => ['per_order' => 0, 'per_day' => 0],
        'basic' => ['per_order' => 7_000_000, 'per_day' => 7_000_000],        // 70,000.00
        'standard' => ['per_order' => 25_000_000, 'per_day' => 50_000_000],   // 250,000.00 / 500,000.00
        // verified businesses' wallets (API): sample figures, confirm before live (DECISIONS-FOR-APPROVAL.md)
        'business' => ['per_order' => 100_000_000, 'per_day' => 1_000_000_000],   // 1,000,000.00 / 10,000,000.00
    ],

    // Each bank's M-PESA paybill, for paying a bank account (account number = the bank account). CHECK before going live.
    'bank_paybills' => [
        'equity' => '247247', 'kcb' => '522522', 'ncba' => '880100', 'imbank' => '542542',
        'coop' => '400200', 'absa' => '303030', 'stanbic' => '600100', 'family' => '222111',
    ],

    'banks' => [
        'equity' => 'Equity Bank', 'kcb' => 'KCB Bank', 'ncba' => 'NCBA Bank', 'imbank' => 'I&M Bank',
        'coop' => 'Co-operative Bank', 'absa' => 'Absa Bank', 'stanbic' => 'Stanbic Bank', 'family' => 'Family Bank',
    ],
];
