<?php

// KYC rules for every account (App\Support\KycRules, you decided 8 Dec)
return [
    // Staff who are not verified see a reminder until this date (Nairobi), then only their verification and the review queue
    'staff_from' => env('KYC_STAFF_FROM', '2026-12-15'),
    // A case waiting for a staff decision longer than this alerts staff (email once a day, and on Verifications)
    'overdue_hours' => (int) env('KYC_OVERDUE_HOURS', 24),
];
