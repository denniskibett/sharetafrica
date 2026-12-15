<?php

// Sign-up (you decided, 15 Dec: open to the public). Open: a new account goes straight to setup (choose how you use
// Sharet, then verify). Closed (SIGNUP_OPEN=false): new accounts wait on the waiting list for an invite, as before.
return [
    'open' => (bool) env('SIGNUP_OPEN', true),
];
