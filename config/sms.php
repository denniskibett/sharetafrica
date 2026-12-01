<?php

/*
| SMS: KenyaSMS only, on Sharet's SHARETENT account. The key is saved on Integrations › KenyaSMS (encrypted in the
| database), never in .env; no key there means no SMS is sent. Nothing secret lives in this file.
*/
return [
    'kenyasms' => [
        'base_url' => 'https://kenyasms.com/api/v1', // used when the card has no API URL
        'sender_id' => 'SHARETENT', // fixed: Sharet's SMS and one-time codes always go as SHARETENT
        'default_type' => 'transactional',
    ],

    // Every test SMS (Integrations › Send test SMS) goes to this number, never to a customer
    'test_to' => env('SMS_TEST_TO', '0717492048'),
];
