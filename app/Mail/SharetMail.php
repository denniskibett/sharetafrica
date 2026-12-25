<?php

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Address;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

/**
 * Every Sharet email, on the emails.message template unless $data['view'] names another. Add new ones as named constructors
 * and list them in previews() so they show up on Administration › Email designs.
 */
class SharetMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(public string $subjectLine, public array $data, public ?string $replyToAddress = null) {}

    /** Set on payment emails: [this email's id, the running thread's id] so mail apps keep one thread per wallet. */
    public ?array $thread = null;

    public function headers(): \Illuminate\Mail\Mailables\Headers
    {
        if (! $this->thread) {
            $url = $this->data['unsubscribeUrl'] ?? null;

            return new \Illuminate\Mail\Mailables\Headers(text: $url ? \App\Support\Greeting::headers($url) : []);
        }
        [$id, $root] = $this->thread;

        return new \Illuminate\Mail\Mailables\Headers(messageId: $id, references: [$root], text: ['In-Reply-To' => '<'.$root.'>']);
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: $this->subjectLine,
            replyTo: $this->replyToAddress ? [new Address($this->replyToAddress)] : [],
        );
    }

    public function content(): Content
    {
        return new Content(view: $this->data['view'] ?? 'emails.message', text: $this->data['text'] ?? null, with: $this->data + ['subjectLine' => $this->subjectLine]);
    }

    /**
     * A finished payment above the receipt threshold (App\Support\Receipt), with the PDF attached. Every payment email
     * of one wallet runs in ONE thread per person: their personal wallet, or each business they own (same subject,
     * References / In-Reply-To pointing at that wallet's thread). $viewer = whose side the receipt shows (the business
     * wallet for a business); $to = the person it goes to.
     */
    public static function transactionReceipt(\App\Models\RampOrder $order, User $viewer, ?User $to = null, ?\App\Models\Company $business = null): self
    {
        $to ??= $viewer;
        $p = $order->present($viewer);
        $in = $p['incoming'] || $p['top_up'];
        $subject = $business ? $business->name.' · payments on Sharet' : 'Your payments on Sharet';
        $scope = $business ? 'c'.$business->id : 'p';
        $domain = parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'sharet.africa';

        $mail = new self($subject, [
            'preheader' => $p['title'].' · '.$p['state']['label'],
            'eyebrow' => 'Sharet receipt',
            'heading' => ($in ? '+ KES ' : '− KES ').$p[$in ? 'amount' : 'total'],
            'lines' => [$p['title'].'. '.$p['state']['label'].'.', 'Your receipt is below and attached as a PDF.'],
            'details' => $order->receipt($viewer),
            'after' => ['If you did not make this payment, reply to this email straight away.'],
        ]);
        $mail->data['preheader'] = ($in ? 'Received ' : 'Sent ').'KES '.$p[$in ? 'amount' : 'total'].' · '.$order->reference().' · '.$mail->data['preheader'];
        $mail->thread = ['pay-'.$order->uuid.'-'.$order->status.'-'.$to->id.'@'.$domain, 'payments-'.$scope.'-'.$to->id.'@'.$domain];

        return $mail;
    }

    /** A short heads-up about the person's own money (scheduled payments, budgets): heading, a few lines, one button. */
    public static function notice(string $subject, string $heading, array $lines, ?array $button = null): self
    {
        return new self($subject, array_filter([
            'preheader' => $lines[0] ?? $heading, 'eyebrow' => 'Sharet', 'heading' => $heading, 'lines' => $lines, 'button' => $button,
            'after' => ['You can change this any time in Sharet.'],
        ]));
    }

    /** Contact form audience codes (HomeController::storeContact) as people read them. */
    public const AUDIENCES = [
        'merchant' => 'Merchant', 'individual' => 'Individual', 'trader' => 'Trader / importer / exporter',
        'developer' => 'Developer or platform', 'institution' => 'Institution (white-label)',
        'press' => 'Press', 'career' => 'Job seeker', 'other' => 'Other',
    ];

    /** To the person who used the contact form. $note = the validated form + received_at. */
    public static function contactThanks(array $note): self
    {
        return new self('Thank you — we got your note', [
            'preheader' => 'A real person on the Sharet team will reply within 48 working hours.',
            'eyebrow' => 'Message received',
            'heading' => 'Thank you, '.str($note['name'])->before(' ').'.',
            'lines' => [
                'Your note reached the Sharet team. A real person reads every message and will reply to this email address within 48 working hours.',
                'Here is a copy of what you sent, for your records:',
            ],
            'details' => array_filter([
                'You are' => self::AUDIENCES[$note['audience'] ?? ''] ?? null,
                'Business' => $note['business'] ?? null,
                'Country' => $note['country'] ?? null,
                'Message' => $note['brief'] ?? null,
            ]),
            'after' => ['If something is urgent, reply to this email and it goes straight to us.'],
        ]);
    }

    /** To the Sharet inbox, with reply-to set to the sender. */
    public static function contactReceived(array $note): self
    {
        $audience = self::AUDIENCES[$note['audience'] ?? ''] ?? 'Contact';

        return new self("New enquiry: {$audience} — {$note['name']}", [
            'preheader' => str($note['brief'] ?? '')->limit(90),
            'eyebrow' => 'Website contact form',
            'heading' => "{$note['name']} wrote in",
            'lines' => ['Reply to this email to answer them directly. It is also in Administration › Enquiries.'],
            'details' => array_filter([
                'Audience' => $audience,
                'Name' => $note['name'],
                'Email' => $note['email'],
                'Phone' => $note['phone'] ?? null,
                'Business' => $note['business'] ?? null,
                'Country' => $note['country'] ?? null,
                'Message' => $note['brief'] ?? null,
                'Received' => isset($note['received_at']) ? $note['received_at']->timezone('Africa/Nairobi')->format('j M Y, H:i').' EAT' : null,
            ]),
            'signoff' => 'Sharet website',
        ], $note['email']);
    }

    /**
     * To the team inbox for any website form (App\Support\FormIntake): the reference, what was sent, a button to
     * Administration › Enquiries; the PDF is attached by FormIntake. Reply-to is the sender.
     */
    public static function formReceived(\App\Models\Enquiry $enquiry): self
    {
        $m = $enquiry->meta ?? [];
        $person = $enquiry->user;

        return new self(($m['form_name'] ?? 'Website form').' '.($m['ref'] ?? '').' — '.($person?->name ?: $person?->email ?: 'website visitor'), [
            'preheader' => str($enquiry->brief)->limit(90),
            'eyebrow' => ($m['form_name'] ?? 'Website form').' · '.($m['ref'] ?? ''),
            'heading' => ($person?->name ?: 'Someone').' sent the '.strtolower($m['form_name'] ?? 'website').' form',
            'lines' => ['Reply to this email to answer them directly. The full submission is attached as a PDF and is in Administration › Enquiries.'],
            'details' => array_filter([
                'Reference' => $m['ref'] ?? null,
                'Name' => $person?->name,
                'Email' => $person?->email,
                'Phone' => $person?->phone,
                'Business' => $enquiry->business,
            ]) + array_map(fn ($v) => is_array($v) ? implode(', ', $v) : (string) $v, $m['rows'] ?? []) + array_filter([
                'Message' => $enquiry->brief,
                'Received' => $enquiry->created_at?->timezone('Africa/Nairobi')->format('j M Y, H:i').' EAT',
            ]),
            'detailsTitle' => 'What they sent',
            'button' => ['label' => 'Open Enquiries', 'url' => route('admin.contact.index')],
            'signoff' => 'Sharet website',
        ], $person?->email);
    }

    /** Trade or developer application received (HomeController). */
    public static function applicationReceived(User $user, string $kind): self
    {
        [$what, $when] = $kind === 'trade'
            ? ['trade application', 'Our trade team will be in touch within 1–2 working days.']
            : ['developer request', 'Sandbox access is usually granted within one working day.'];

        return new self("We received your {$what}", [
            'preheader' => $when,
            'eyebrow' => 'Application received',
            'heading' => 'Thank you, '.str($user->name)->before(' ').'.',
            'lines' => ["Your {$what} reached the Sharet team. {$when}", 'You do not need to do anything else for now. Reply to this email if you want to add details.'],
        ]);
    }

    /** After signing up: they are on the waiting list until the team assigns a lane. */
    public static function waitingList(User $user): self
    {
        return new self('Welcome to Sharet — you are on the list', [
            'preheader' => 'Thank you for signing up. Here is what happens next.',
            'eyebrow' => 'Welcome',
            'heading' => 'Thank you for joining, '.str($user->name)->before(' ').'.',
            'lines' => [
                'Your Sharet account is created. We are opening access in stages so every new wallet, merchant and business gets a proper start.',
                'Our team will review your sign-up and email you as soon as your account is ready. You can sign in at any time to check your status.',
            ],
            'button' => ['label' => 'Sign in to Sharet', 'url' => route('login')],
            'after' => ['The person you send money to never needs a Sharet account: that part works from day one.'],
        ]);
    }

    /** Admin invited them off the waiting list; they finish onboarding themselves. */
    /** Sign-up is open: the account is ready to set up straight away. */
    public static function welcome(User $user): self
    {
        return new self('Welcome to Sharet', [
            'preheader' => 'Your account is ready. Two short steps and you can send money.',
            'eyebrow' => 'Welcome',
            'heading' => 'Welcome to Sharet, '.str($user->name)->before(' ').'.',
            'lines' => [
                'Your account is ready. Finish setting it up: choose how you will use Sharet, then verify with your ID and a quick selfie. It takes a few minutes.',
                'Once you are verified you can send money to M-PESA, banks and other Sharet wallets, and the fee is always on the screen before you pay.',
            ],
            'button' => ['label' => 'Finish setting up', 'url' => route('onboarding.welcome')],
            'after' => ['Questions? Reply to this email and a person on the team will help.'],
        ]);
    }

    public static function invited(User $user): self
    {
        return new self('You are invited to Sharet', [
            'preheader' => 'Your turn has come. Finish setting up your account.',
            'eyebrow' => 'You are in',
            'heading' => 'It is your turn, '.str($user->name)->before(' ').'.',
            'lines' => ['Sharet is now open: you are off the waiting list. Sign in, choose how you will use Sharet, and verify with your ID and a quick selfie. It takes a few minutes.'],
            'button' => ['label' => 'Finish setting up', 'url' => route('onboarding.welcome')],
            'after' => ['Signed up through a form without choosing a password? Use "Forgot password" on the sign-in page to set one.', 'Questions? Reply to this email and a person on the team will help.'],
        ]);
    }

    /** Integrations › Email (SMTP) › Send test email. */
    public static function test(User $to, string $via): self
    {
        return new self('Sharet test email', [
            'preheader' => 'Your email settings work.',
            'eyebrow' => 'Email settings',
            'heading' => 'Your email settings work.',
            'lines' => ["This test was sent through {$via} to check that Sharet can deliver email for you.", 'Receipts, thank-you notes and account emails will now go out from the same address.'],
            'details' => ['Sent to' => $to->email, 'Sent' => now()->timezone('Africa/Nairobi')->format('j M Y, H:i').' EAT'],
        ]);
    }

    /** Password reset and email verification use the same design (AppServiceProvider). */
    public static function action(string $subject, string $eyebrow, string $heading, array $lines, string $buttonLabel, string $url, array $after = []): self
    {
        return new self($subject, compact('eyebrow', 'heading', 'lines', 'after') + [
            'preheader' => $lines[0] ?? '',
            'button' => ['label' => $buttonLabel, 'url' => $url],
        ]);
    }

    public static function christmas(User $user, string $unsubscribeUrl, ?string $seenUrl = null): self
    {
        return new self('Merry Christmas from Sharet', [
            'view' => 'emails.christmas',
            'text' => 'emails.christmas-text',
            'firstName' => strtok(trim((string) ($user->first_name ?: $user->name)), ' ') ?: 'there',
            'unsubscribeUrl' => $unsubscribeUrl,
            'seenUrl' => $seenUrl,
        ]);
    }

    /** A day on the greetings calendar (App\Support\Greeting::mail). $words has subject, heading, body1 and body2. */
    public static function greeting(string $key, string $alt, array $words, string $unsubscribeUrl, ?string $seenUrl = null): self
    {
        return new self($words['subject'], $words + ['view' => 'emails.greeting', 'text' => 'emails.greeting-text', 'key' => $key, 'alt' => $alt, 'unsubscribeUrl' => $unsubscribeUrl, 'seenUrl' => $seenUrl]);
    }

    /** Sample of each email for the preview page. */
    public static function previews(): array
    {
        $user = new User(['name' => 'Amina Wanjiru', 'email' => 'amina@example.com']);
        $message = [
            'audience' => 'merchant', 'name' => 'Amina Wanjiru', 'email' => 'amina@example.com',
            'phone' => '+254 712 000 000', 'business' => 'Nairobi Events Co.', 'country' => 'Kenya',
            'brief' => "We sell event tickets and take M-PESA and cards.\nWe want one wallet and faster settlement.",
            'received_at' => now(),
        ];

        return [
            'contact-thanks' => ['Contact form: thank you (to the sender)', self::contactThanks($message)],
            'contact-received' => ['Contact form: new message (to the team)', self::contactReceived($message)],
            'form-received' => ['Any website form: new submission with PDF (to the team)', self::formReceived(tap(new \App\Models\Enquiry([
                'audience' => 'merchant', 'business' => 'Nairobi Events Co.', 'brief' => $message['brief'],
                'meta' => ['ref' => 'SC-7KQ2XD', 'form' => 'contact', 'form_name' => 'Contact form', 'rows' => ['You are' => 'Merchant', 'Country' => 'Kenya']],
            ]), fn ($e) => $e->setRelation('user', $user)->created_at = now()))],
            'welcome' => ['Sign-up: welcome (sign-up open)', self::welcome($user)],
            'waiting-list' => ['Sign-up: welcome and waiting list', self::waitingList($user)],
            'trade-received' => ['Trade application received', self::applicationReceived($user, 'trade')],
            'developer-received' => ['Developer request received', self::applicationReceived($user, 'developer')],
            'invited' => ['Waiting list: invited to finish setting up', self::invited($user)],
            'password-reset' => ['Password reset', self::passwordReset('https://sharet.africa/reset-password/…')],
            'email-code' => ['Sign-up: email code', self::emailCode('482913')],
            'verify-email' => ['Verify email address', self::verifyEmail('https://sharet.africa/verify-email/…')],
            'christmas' => ['Christmas greeting', self::christmas($user, 'https://sharet.africa/unsubscribe/…')],
            'test' => ['Test email (Integrations › Email)', self::test($user, 'smtp.example.com')],
        ];
    }

    public static function passwordReset(string $url): self
    {
        return self::action('Reset your Sharet password', 'Account security', 'Reset your password',
            ['We received a request to reset the password for your Sharet account.'], 'Choose a new password', $url,
            ['This link expires in '.config('auth.passwords.users.expire', 60).' minutes. If you did not ask for a reset, ignore this email: your password stays the same.']);
    }

    /** Sign-up email code (App\Support\EmailCode). */
    public static function emailCode(string $code): self
    {
        return new self("{$code} is your Sharet code", [
            'preheader' => "Your Sharet code is {$code}. It expires in ".\App\Support\EmailCode::TTL_MINUTES.' minutes.',
            'eyebrow' => 'Confirm your email',
            'heading' => $code,
            'lines' => ['Enter this code on the Sharet sign-up page to confirm this is your email address.',
                'It expires in '.\App\Support\EmailCode::TTL_MINUTES.' minutes. Sharet staff will never ask you for it.'],
            'after' => ['If you did not create a Sharet account, ignore this email.'],
        ]);
    }

    public static function verifyEmail(string $url): self
    {
        return self::action('Confirm your email address', 'One last step', 'Confirm your email address',
            ['Please confirm this is your email address so we can send you receipts and account alerts.'], 'Confirm email address', $url,
            ['If you did not create a Sharet account, ignore this email.']);
    }
}
