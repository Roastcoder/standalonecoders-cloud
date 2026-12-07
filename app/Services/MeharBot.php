<?php

namespace App\Services;

use App\Models\AiSettings;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;

/**
 * Fork-only: Mehar Advisory inside Yogii, the WhatsApp assistant. A dashboard user logs in (OTP to their number, or ID and password)
 * and then works through numbered menus: find a loan file or payment application, RC search, challan check,
 * PDFs and documents. Every call goes to the Mehar backend with the user's own token, so the backend's
 * permissions apply exactly as in the dashboard. The session lives 12 hours in the cache, token encrypted.
 */
class MeharBot
{
    private const SESSION_HOURS = 12;

    private const MAX_LOGIN_ATTEMPTS = 3;

    private const LIST_LIMIT = 10;

    /** @var array<int, string|array{text: string, file: string, filename: string, mimetype: string}> */
    private array $replies = [];

    private array $session = [];

    public function __construct(private string $number, private ?string $apiUrl = null)
    {
        $this->apiUrl ??= AiSettings::current()->mehar_api_url;
        $this->session = Cache::get(self::key($number), []);
    }

    public static function enabled(): bool
    {
        return filled(AiSettings::current()->mehar_api_url);
    }

    /** The bot takes the message when this number has a session or asks to log in. */
    public static function wants(string $number, string $body): bool
    {
        return self::enabled() && (Cache::has(self::key($number)) || preg_match('/^\s*(login|mehar)\s*$/i', $body));
    }

    private static function key(string $number): string
    {
        return 'mehar-bot:'.preg_replace('/\D/', '', $number);
    }

    /**
     * Handles one message and returns the replies to send: texts, or files with a caption.
     *
     * @param  array{id: string, mimetype: string, filename: ?string, size: int}|null  $media
     * @return array<int, string|array{text: string, file: string, filename: string, mimetype: string}>
     */
    public function handle(string $body, ?array $media = null): array
    {
        $text = trim($body);
        $command = strtolower($text);

        try {
            if (in_array($command, ['logout', 'log out', 'exit'], true)) {
                $this->forget('Logged out of Mehar Advisory. Send *login* to log in again.');
            } elseif (! isset($this->session['token'])) {
                $this->login($text);
            } elseif (in_array($command, ['menu', 'hi', 'hello', 'start', 'login', 'mehar'], true) || ($command === '0' && in_array($this->step(), ['menu', 'find-loan', 'find-payment', 'rc', 'challan', 'loans', 'payments', 'pick'], true))) {
                $this->menu();
            } elseif ($media || in_array($this->step(), ['upload', 'payment-action'], true) || ! $this->direct($text)) {
                $this->step($text, $media);
            }
        } catch (ConnectionException) {
            $this->say('The Mehar server is not reachable right now. Try again in a minute.');
        }
        $this->save();

        return $this->replies;
    }

    private function step(?string $text = null, ?array $media = null): string
    {
        $step = $this->session['step'] ?? 'menu';
        if ($text === null) {
            return $step;
        }

        match ($step) {
            'menu' => $this->menuChoice($text),
            'find-loan' => $this->findLoans($text),
            'loans' => $this->openFromList($text, fn (string $id) => $this->showLoan($id)),
            'loan' => $this->loanChoice($text),
            'documents' => $this->documentChoice($text),
            'cibil' => $this->creditReportChoice($text),
            'pick' => $this->pickChoice($text),
            'upload' => $this->upload($text, $media),
            'find-payment' => $this->findPayments($text),
            'payments' => $this->openFromList($text, fn (string $id) => $this->showPayment($id)),
            'payment' => $this->paymentChoice($text),
            'payment-action' => $this->paymentAction($text),
            'rc' => $this->rcSearch($text),
            'challan' => $this->challanCheck($text),
            default => $this->menu(),
        };

        return $step;
    }

    /**
     * Chat instead of the menu, the user's choice. A bare loan or vehicle number asks what they want for it;
     * "MEHCAR0737 pdf" or "RJ60HS6517 challan" act at once; any other sentence is read by the Yogii model
     * ("jaygopal ki file", "who owns RJ14AB1234") and either acted on or answered. Small numbers pick menu options.
     */
    private function direct(string $text): bool
    {
        $lower = Str::lower($text);
        $has = fn (string $words) => (bool) preg_match('/\b('.$words.')\b/u', $lower);
        $waiting = in_array($this->step(), ['find-loan', 'find-payment', 'rc', 'challan'], true);
        if ($waiting && ! $has('rc|challans?|chalan|loan|file|payments?|pay|pdf|download|docs?|documents?|owner|cibil')) {
            return false;
        }
        if (ctype_digit($text)) {
            // Menu numbers are short; a long number is a mobile or file number to search for.
            if (strlen($text) < 5) {
                return false;
            }
            $this->findLoans($text);

            return true;
        }
        $vehicle = preg_match('/\b([a-z]{2}\s?\d{1,2}\s?[a-z]{0,3}\s?\d{4})\b/i', $text, $m) ? strtoupper(preg_replace('/\s/', '', $m[1])) : null;
        $code = preg_match('/\b((?=[a-z\-\/]*\d)(?=[\d\-\/]*[a-z])[a-z0-9\-\/]{5,20})\b/i', $text, $m) ? strtoupper($m[1]) : null;
        $identifier = $vehicle ?? $code;

        if ($identifier && strtoupper(preg_replace('/[^A-Za-z0-9\-\/]/', '', $text)) === $identifier) {
            $this->askWhat($identifier, $vehicle !== null);

            return true;
        }
        // Instant: a number with a clear keyword.
        $intent = match (true) {
            ! $identifier => null,
            $has('challans?|chalan|e-?challan') => 'challan',
            $has('cibil|credit|score') => 'cibil',
            $has('rc|owner|registration|vahan') => 'rc',
            $has('payments?|pay|utr|voucher') => 'payments',
            $has('pdf|download') => 'loan_pdf',
            $has('docs?|documents?|kagaz|papers') => 'documents',
            $has('loan|file|details?') => 'loan',
            default => null,
        };
        if ($intent) {
            $this->act($intent, $identifier);

            return true;
        }

        // Anything else: Yogii reads it. Without the model, a short name is searched and the rest is chat.
        [$intent, $query] = $this->understand($text) ?? [null, ''];
        if ($intent === null) {
            $name = $this->nameIn($lower);
            if ($identifier) {
                $this->askWhat($identifier, $vehicle !== null);
            } elseif (! $name || $this->findLoans($name, quiet: true) === 0) {
                $this->askYogii($text);
            }

            return true;
        }
        $intent === 'chat' ? $this->askYogii($text) : $this->act($intent, $query ?: (string) $identifier);

        return true;
    }

    /** "What do you want for MEHCAR0737?" with the options that fit a loan number or a vehicle number. */
    private function askWhat(string $identifier, bool $vehicle): void
    {
        $options = $vehicle
            ? ['loan' => 'Loan file', 'rc' => 'RC details', 'challan' => 'Challan check', 'payments' => 'Payment applications']
            : ['loan' => 'Loan file', 'loan_pdf' => 'Loan PDF', 'documents' => 'Documents', 'payments' => 'Payment applications'];
        if ($this->canSeeCibil()) {
            $options['cibil'] = 'CIBIL reports';
        }
        $this->session['step'] = 'pick';
        $this->session['pick'] = ['id' => $identifier, 'options' => array_keys($options)];
        $this->say("What do you want for *{$identifier}*?\n\n".collect(array_values($options))->map(fn (string $label, int $i) => '*'.($i + 1)."* {$label}")->implode("\n")."\n*0* Menu");
    }

    private function pickChoice(string $text): void
    {
        $pick = $this->session['pick'] ?? null;
        $intent = ctype_digit($text) && $pick ? ($pick['options'][(int) $text - 1] ?? null) : null;
        $intent ? $this->act($intent, $pick['id']) : $this->say('Reply with a number from the list, or *0* for the menu.');
    }

    /** Does what the user asked for, for a loan number, vehicle number or name. */
    private function act(string $intent, string $query): void
    {
        $query = trim($query);
        if ($query === '' && $intent !== 'chat') {
            [$this->session['step'], $prompt] = match ($intent) {
                'rc' => ['rc', 'Which vehicle number?'],
                'challan' => ['challan', 'Which vehicle number should I check for challans?'],
                'payments' => ['find-payment', 'Which loan number, vehicle number or name?'],
                default => ['find-loan', 'Which loan number, vehicle number or name?'],
            };
            $this->say($prompt."\n\n*0* Back");

            return;
        }
        match ($intent) {
            'rc' => [$this->session['step'] = 'rc', $this->rcSearch($query)],
            'challan' => [$this->session['step'] = 'challan', $this->challanCheck($query)],
            'payments' => $this->findPayments($query),
            default => $this->findLoans($query),
        };
        // PDF, documents and CIBIL go one step further when the search opened a single file.
        if (($this->session['step'] ?? null) === 'loan' && in_array($intent, ['loan_pdf', 'documents', 'cibil'], true)) {
            $this->loanChoice(['loan_pdf' => '1', 'documents' => '2', 'cibil' => '6'][$intent]);
        }
    }

    private const INTENTS = ['loan', 'loan_pdf', 'documents', 'payments', 'rc', 'challan', 'cibil', 'chat'];

    /**
     * What a free sentence asks for, read by the local Yogii model: [intent, name or number], or null without the model.
     *
     * @return array{0: string, 1: string}|null
     */
    private function understand(string $text): ?array
    {
        $examples = [
            'jaygopal ki file dikhao' => ['loan', 'jaygopal'],
            'show loan of ravi kumar' => ['loan', 'ravi kumar'],
            'MEHCAR0737 ki pdf bhejo' => ['loan_pdf', 'MEHCAR0737'],
            'send documents of sunita devi' => ['documents', 'sunita devi'],
            'ramesh ke payment ka status' => ['payments', 'ramesh'],
            'who is the owner of RJ14AB1234' => ['rc', 'RJ14AB1234'],
            'RJ60HS6517 pe kitne challan hai' => ['challan', 'RJ60HS6517'],
            'cibil score of mohan lal' => ['cibil', 'mohan lal'],
            'good morning' => ['chat', ''],
            'how does foreclosure work?' => ['chat', ''],
            'EMI kaise calculate hoti hai' => ['chat', ''],
        ];
        $messages = [['role' => 'system', 'content' => 'You read WhatsApp messages from vehicle-loan office staff (Hindi or English) and reply with JSON only: {"intent": "...", "query": "..."}. intent is one of: '.implode(', ', self::INTENTS).'. query is the customer name, loan number or vehicle number in the message, or "" if there is none. Use chat for greetings, questions and anything that is not a lookup.']];
        foreach ($examples as $example => [$intent, $query]) {
            $messages[] = ['role' => 'user', 'content' => $example];
            $messages[] = ['role' => 'assistant', 'content' => json_encode(['intent' => $intent, 'query' => $query])];
        }
        $messages[] = ['role' => 'user', 'content' => mb_substr($text, 0, 300)];

        $answer = json_decode((string) $this->yogii($messages, ['num_predict' => 60, 'temperature' => 0], 'json', 45), true);
        $intent = is_array($answer) ? ($answer['intent'] ?? null) : null;
        if (! in_array($intent, self::INTENTS, true)) {
            return null;
        }
        $query = is_string($answer['query'] ?? null) ? mb_substr(trim($answer['query']), 0, 60) : '';

        return [$intent, $query];
    }

    /** The name in a short search sentence, without the filler words; null for questions and longer chat. */
    private function nameIn(string $lower): ?string
    {
        if (str_contains($lower, '?') || str_word_count($lower) > 6) {
            return null;
        }
        $filler = '/\b(show|find|search|open|get|check|details?|of|for|the|a|an|me|my|please|pls|plz|loan|loans|file|files|customer|applicant|name|ki|ka|ke|ko|dikhao|dikha|batao|bata|do|hai|wala|wali|kaun|kya)\b/u';
        $name = trim(preg_replace('/\s+/', ' ', preg_replace($filler, ' ', $lower)));

        return preg_match('/^[\p{L} .]{3,40}$/u', $name) && ! in_array($name, ['hi', 'hello', 'thanks', 'thank you', 'ok', 'okay', 'yes', 'no', 'help'], true) ? $name : null;
    }

    // Login

    private function login(string $text): void
    {
        $step = $this->session['step'] ?? null;
        $attempts = $this->session['attempts'] ?? 0;

        if ($step === null || in_array(strtolower($text), ['login', 'mehar'], true)) {
            $this->session = ['step' => 'login-id'];
            $this->say("*Yogii · Mehar Advisory login*\n\nSend your registered *mobile number* or *email*.");

            return;
        }
        if ($step === 'login-id' && $text !== '') {
            $digits = preg_replace('/\D/', '', $text);
            // A mobile number gets an OTP by SMS; anything else (an email or user ID) gets a password.
            if (! str_contains($text, '@') && strlen($digits) >= 10 && strlen($digits) <= 12 && preg_match('/^[\d\s+\-()]+$/', $text)) {
                $phone = substr($digits, -10);
                $response = $this->api()->post('/api/auth/request-otp', ['phone' => $phone, 'purpose' => 'login']);
                if ($response->status() === 404) {
                    $this->say("No dashboard account uses this number.\nSend another mobile number, or your *email* to log in with a password.");

                    return;
                }
                if (! $response->successful()) {
                    $this->say('Could not send the OTP: '.$this->error($response));

                    return;
                }
                $this->session['step'] = 'otp';
                $this->session['login_phone'] = $phone;
                $this->say('An OTP was sent to ••••••'.substr($phone, -4).'. Send it here.');

                return;
            }
            $this->session['step'] = 'login-password';
            $this->session['login_id'] = mb_substr($text, 0, 200);
            $this->say("Now send your password.\n\n🔒 After logging in, delete that message from this chat: WhatsApp keeps it in the chat history.");

            return;
        }
        if ($step === 'otp' && preg_match('/^\d{4,8}$/', $text)) {
            $response = $this->api()->post('/api/auth/verify-otp', ['phone' => $this->session['login_phone'] ?? '', 'otp' => $text, 'purpose' => 'login']);
            $this->finishLogin($response, $attempts, 'Wrong or expired OTP.');

            return;
        }
        if ($step === 'login-password' && $text !== '') {
            $response = $this->api()->post('/api/auth/login', ['email' => $this->session['login_id'] ?? '', 'password' => $text]);
            $this->finishLogin($response, $attempts, 'Wrong email or password.');

            return;
        }
        $this->say(match ($step) {
            'otp' => 'Send the OTP digits, or *login* to start again.',
            default => 'Send *login* to start again.',
        });
    }

    private function finishLogin(Response $response, int $attempts, string $wrong): void
    {
        $token = $response->json('token');
        if (! $response->successful() || ! is_string($token)) {
            if (++$attempts >= self::MAX_LOGIN_ATTEMPTS) {
                $this->forget("{$wrong} Too many tries: send *login* to start again.");

                return;
            }
            $this->session['attempts'] = $attempts;
            $this->say("{$wrong} Try again.");

            return;
        }
        $this->session = [
            'token' => Crypt::encryptString($token),
            'name' => (string) $response->json('user.name', ''),
            'role' => (string) $response->json('user.role', ''),
            'step' => 'menu',
        ];
        $this->menu('✅ Logged in as *'.($this->session['name'] ?: 'you').'*.');
    }

    // Menu

    private const MENU_ITEMS = [
        'loan' => ['📁', 'Loan files', 'find-loan', 'Send a loan number, file number, RC number, or the applicant or customer name.'],
        'payment' => ['💳', 'Payment applications', 'find-payment', 'Send a loan number, RC number, or the applicant, customer or beneficiary name.'],
        'rc' => ['🚗', 'RC search', 'rc', 'Send the vehicle number, for example RJ14AB1234.'],
        'challan' => ['🚦', 'Challan check', 'challan', 'Send the vehicle number to check challans.'],
        'queue' => ['✅', 'Waiting for me', null, null],
        'summary' => ['📊', 'My summary', null, null],
    ];

    /** Payment statuses each role acts on next, from the backend's manager-action rules. */
    private const QUEUE = [
        'insurance_manager' => ['submitted'],
        'rbm' => ['submitted', 'insurance_approved'],
        'admin' => ['submitted', 'insurance_approved'],
        'super_admin' => ['submitted', 'insurance_approved'],
        'di' => ['manager_approved', 'account_processing', 'voucher_created', 'payment_released'],
        'accountant' => ['manager_approved', 'account_processing', 'accounts_processing', 'voucher_created', 'payment_released'],
        'accounts' => ['manager_approved', 'account_processing', 'accounts_processing', 'voucher_created', 'payment_released'],
    ];

    /** Each role group's desk: its title, its menu entries in order, and what its queue is called. */
    private function desk(): array
    {
        $role = strtolower($this->session['role'] ?? '');

        return match (true) {
            in_array($role, ['super_admin', 'admin', 'company_admin', 'franchise_admin'], true) => ['🛡️ Admin desk', ['queue', 'summary', 'loan', 'payment', 'rc', 'challan'], 'Payments to approve'],
            $role === 'rbm' => ['🧭 RBM desk', ['queue', 'loan', 'payment', 'summary', 'rc', 'challan'], 'Payments to approve'],
            $role === 'insurance_manager' => ['☂️ Insurance desk', ['queue', 'payment', 'loan', 'summary'], 'Insurance to check'],
            $role === 'di' => ['📦 Disbursement desk', ['queue', 'payment', 'loan', 'summary'], 'Disbursements to check'],
            in_array($role, ['accountant', 'accounts'], true) => ['🧾 Accounts desk', ['queue', 'payment', 'loan', 'summary'], 'Payments to process'],
            $role === 'pdd_manager' => ['📋 PDD desk', ['loan', 'rc', 'challan', 'summary'], ''],
            $role === 'manager' || str_ends_with($role, '_manager') => ['👔 Manager desk', ['loan', 'payment', 'summary', 'rc', 'challan'], ''],
            in_array($role, ['sales', 'employee', 'broker'], true) => ['🚀 Sales desk', ['loan', 'payment', 'rc', 'challan', 'summary'], ''],
            in_array($role, ['ops', 'operations'], true) => ['⚙️ Operations desk', ['loan', 'rc', 'challan', 'payment', 'summary'], ''],
            $role === 'bank' => ['🏦 Bank desk', ['loan', 'summary'], ''],
            default => ['🏦 Mehar Advisory', ['loan', 'payment', 'rc', 'challan', 'summary'], ''],
        };
    }

    private function menuItems(): array
    {
        return $this->desk()[1];
    }

    private function menu(string $lead = ''): void
    {
        $this->session['step'] = 'menu';
        $role = strtolower($this->session['role'] ?? '');
        $name = $this->session['name'] ?? '';
        $items = collect($this->menuItems())->map(function (string $key, int $i) {
            $label = self::MENU_ITEMS[$key][1];
            $label = $key === 'queue' ? $this->desk()[2] : $label;
            $extra = match (true) {
                $key === 'loan' && $this->canSeeCibil() => ' · CIBIL',
                default => '',
            };

            return '*'.($i + 1)."* {$label}{$extra}";
        })->implode("\n");
        $tips = match (true) {
            $this->isApprover() && ! $this->canSeeCibil() => ['*MEHCAR0737 payment*', '*jaygopal ka payment*', '*MEHCAR0737 pdf*'],
            $this->canSeeCibil() => ['*MEHCAR0737*', '*jaygopal ki file*', '*MEHCAR0737 cibil*', '*RJ60HS6517 challan*'],
            default => ['*MEHCAR0737*', '*jaygopal ki file*', '*rc RJ60HS6517*', '*MEHCAR0737 pdf*'],
        };
        $this->say(trim($lead."\n\n*{$this->desk()[0]}*\n".($name !== '' ? "👤 {$name}".($role !== '' ? ' · '.Str::headline($role) : '')."\n" : '')
            ."\nChoose an option, or just type what you need.\n\n{$items}\n*9* Log out\n\n> Try: ".implode(', ', $tips)."\n\n_Mehar Advisory · Send menu any time_"));
    }

    private function menuChoice(string $text): void
    {
        if ($text === '9') {
            $this->forget('👋 Logged out of Mehar Advisory. Send *login* to log in again.');

            return;
        }
        $key = ctype_digit($text) ? ($this->menuItems()[(int) $text - 1] ?? null) : null;
        if (! $key) {
            ctype_digit($text) ? $this->menu('Pick one of the numbers.') : $this->askYogii($text);

            return;
        }
        if ($key === 'queue' || $key === 'summary') {
            $key === 'queue' ? $this->findPayments('', statuses: self::QUEUE[strtolower($this->session['role'] ?? '')]) : $this->summary();

            return;
        }
        [$icon, $label, $this->session['step'], $prompt] = self::MENU_ITEMS[$key];
        $this->say("{$icon} *{$label}*\n{$prompt}\n\n*0* Back");
    }

    // Loan files

    /** Returns how many files were found. Quiet: says nothing when there are none, so the caller can try something else. */
    private function findLoans(string $search, bool $quiet = false): int
    {
        $response = $this->authed()?->get('/api/loans', ['search' => $search]);
        if (! $response) {
            return -1;
        }
        $loans = collect($response->json('data', $response->json()) ?? [])->take(self::LIST_LIMIT)->values();
        if ($loans->isEmpty()) {
            if (! $quiet) {
                $this->say("No loan file found for \"{$search}\". Try another number or name.\n\n*0* Back");
            }

            return 0;
        }
        // A typed loan, file or vehicle number that matches one file exactly opens it straight away.
        $key = fn ($value) => strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $value));
        $exact = $loans->filter(fn (array $loan) => in_array($key($search), array_map($key, [$loan['loan_number'] ?? '', $loan['file_number'] ?? '', $loan['vehicle_number'] ?? '']), true));
        if ($exact->count() === 1) {
            $this->showLoan((string) $exact->first()['id']);

            return 1;
        }
        $this->session['step'] = 'loans';
        $this->session['list'] = $loans->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->say("*Loan files*\n".$loans->map(fn (array $loan, int $i) => ($i + 1).'. '.$this->loanLine($loan))->implode("\n")."\n\nReply with a number to open one. *0* Back");

        return $loans->count();
    }

    private function loanLine(array $loan): string
    {
        return collect([
            $loan['loan_number'] ?? $loan['file_number'] ?? '#'.$loan['id'],
            $loan['applicant_name'] ?? $loan['customer_name'] ?? null,
            $loan['vehicle_number'] ?? null,
            isset($loan['status']) ? Str::headline((string) $loan['status']) : null,
        ])->filter()->implode(' · ');
    }

    private function openFromList(string $text, \Closure $open): void
    {
        $id = ctype_digit($text) ? ($this->session['list'][(int) $text - 1] ?? null) : null;
        if ($id === null) {
            $this->say('Reply with a number from the list, or *0* to go back.');

            return;
        }
        $open($id);
    }

    /** The loan screen: every useful field, grouped. Label => backend field (the first filled one wins). */
    private const LOAN_SECTIONS = [
        'Customer' => [
            'Applicant' => 'applicant_name', 'Customer' => 'customer_name', 'Mobile' => 'mobile', 'PAN' => 'pan_number', 'Aadhaar' => 'aadhar_number',
            'Address' => 'current_address', 'District' => 'current_district', 'State' => 'current_state', 'Pincode' => 'current_pincode',
            'Income source' => 'income_source', 'Monthly income' => 'monthly_income',
        ],
        'Vehicle' => [
            'Number' => 'vehicle_number', 'Maker' => 'maker_name', 'Model' => 'model_variant_name', 'Mfg year' => 'mfg_year',
            'Chassis' => 'chassis_number', 'Engine' => 'engine_number', 'RC owner' => 'rc_owner_name', 'Registered' => 'registration_date',
        ],
        'Loan' => [
            'Loan number' => 'loan_number', 'File number' => 'file_number', 'Bank' => ['bank_name', 'assigned_bank_name'], 'Scheme' => 'scheme', 'Vertical' => 'vertical',
            'Loan amount' => 'loan_amount', 'Sanctioned' => 'sanction_amount', 'Sanction date' => 'sanction_date', 'LTV' => 'ltv', 'IRR' => ['irr', 'interest_rate'],
            'Tenure' => 'tenure', 'EMI' => ['emi_amount', 'emi'], 'EMI start' => 'emi_start_date', 'EMI end' => 'emi_end_date', 'Processing fee' => 'processing_fee',
        ],
        'Disbursement' => [
            'Net disbursement' => 'net_disbursement_amount', 'Disbursed on' => 'disbursement_date', 'In favour of' => 'payment_in_favour',
            'Mehar deduction' => 'mehar_deduction', 'Hold amount' => 'hold_amount', 'Received' => 'received_amount_1', 'Received on' => 'received_date_1',
        ],
        'Insurance' => [
            'Company' => 'insurance_company_name', 'Policy' => 'insurance_policy_number', 'Premium' => 'premium_amount', 'Date' => 'insurance_date',
        ],
        'Status' => [
            'Status' => 'status', 'Stage' => 'workflow_stage', 'With' => 'current_assignee_role', 'Branch' => 'our_branch', 'Sourced by' => 'sourcing_person_name',
            'Logged in' => 'login_date', 'Approved' => 'approval_date', 'PDD' => 'pdd_status', 'RTO agent' => 'rto_agent_name', 'Remark' => 'remark',
        ],
    ];

    private function showLoan(string $id): void
    {
        $response = $this->authed()?->get("/api/loans/{$id}");
        if (! $response) {
            return;
        }
        $loan = (array) $response->json('data', $response->json());
        $number = (string) ($loan['loan_number'] ?? $loan['file_number'] ?? $id);
        $this->session['step'] = 'loan';
        $this->session['loan'] = ['id' => $id, 'number' => $number];

        $sections = collect(self::LOAN_SECTIONS)->map(function (array $fields, string $title) use ($loan) {
            $lines = collect($fields)->map(function ($keys, string $label) use ($loan) {
                $key = collect((array) $keys)->first(fn (string $k) => filled($loan[$k] ?? null));

                return $key ? "*{$label}:* ".$this->value($key, $loan[$key]) : null;
            })->filter();

            return $lines->isEmpty() ? null : "*— {$title} —*\n".$lines->implode("\n");
        })->filter();

        $this->say(Str::limit("📁 *Loan file {$number}*\n\n".$sections->implode("\n\n"), 3600)
            ."\n\n*Reply with a number*\n*1* Loan PDF\n*2* Documents\n*3* Upload a document\n*4* Payment applications\n*5* All fields".($this->canSeeCibil() ? "\n*6* CIBIL reports" : '')."\n*0* Back");
    }

    /** One value as people read it: rupees, dates, masked IDs, Yes/No. */
    private function value(string $key, mixed $value): string
    {
        $text = is_bool($value) ? ($value ? 'Yes' : 'No') : trim((string) $value);
        if (preg_match('/(amount|income|fee|premium|deduction|emi$|^emi_amount$)/', $key) && is_numeric($text)) {
            return $this->money($text);
        }
        if (preg_match('/aadha?r/', $key)) {
            return '•••• •••• '.substr(preg_replace('/\D/', '', $text), -4);
        }
        if (str_contains($key, 'pan_number') && strlen($text) >= 4) {
            return '••••••'.substr($text, -4);
        }
        if (preg_match('/^\d{4}-\d{2}-\d{2}(T[\d:.]+Z?)?$/', $text)) {
            return Carbon::parse($text)->timezone('Asia/Kolkata')->format('d M Y');
        }
        if (in_array($key, ['status', 'workflow_stage', 'current_assignee_role', 'pdd_status', 'payment_type'], true)) {
            return Str::headline($text);
        }

        return Str::limit($text, 120);
    }

    private function loanChoice(string $text): void
    {
        $loan = $this->session['loan'];
        match ($text) {
            '1' => $this->sendPdf("/api/pdf/loan/{$loan['id']}", "Loan-{$loan['number']}.pdf", "Loan file {$loan['number']}"),
            '2' => $this->listDocuments($loan['id']),
            '3' => $this->askUpload(),
            '4' => $this->paymentsOfLoan($loan),
            '6' => $this->canSeeCibil() ? $this->creditReports($loan['id']) : $this->say('Pick a number from the list.'),
            '5' => $this->fullDetails("/api/loans/{$loan['id']}", "📋 *Loan file {$loan['number']}: all fields*"),
            '0' => $this->findLoansAgain(),
            default => $this->say('Pick a number from the list, or *0* to go back.'),
        };
    }

    private function findLoansAgain(): void
    {
        $this->session['step'] = 'find-loan';
        $this->say("Send another loan number, RC number or name.\n\n*0* Menu");
    }

    private function listDocuments(string $loanId): void
    {
        $response = $this->authed()?->get("/api/loans/{$loanId}/documents");
        if (! $response) {
            return;
        }
        $documents = collect($response->json('data', $response->json()) ?? [])->filter(fn ($d) => filled($d['file_url'] ?? null))->take(20)->values();
        if ($documents->isEmpty()) {
            $this->say("No documents on this file yet.\n\n*3* Upload a document\n*0* Back");

            return;
        }
        $this->session['step'] = 'documents';
        $this->session['documents'] = $documents->map(fn (array $d) => ['url' => $d['file_url'], 'name' => $d['document_name'] ?? $d['document_type'] ?? 'document'])->all();
        $this->say("📎 *Documents*\n".$documents->map(fn (array $d, int $i) => ($i + 1).'. '.Str::headline((string) ($d['document_name'] ?? $d['document_type'] ?? 'document')))->implode("\n")."\n\nReply with a number to download it. *0* Back");
    }

    private function documentChoice(string $text): void
    {
        if ($text === '0') {
            $this->showLoan($this->session['loan']['id']);

            return;
        }
        $document = ctype_digit($text) ? ($this->session['documents'][(int) $text - 1] ?? null) : null;
        if (! $document) {
            $this->say('Reply with a number from the list, or *0* to go back.');

            return;
        }
        $extension = pathinfo(parse_url($document['url'], PHP_URL_PATH) ?: '', PATHINFO_EXTENSION) ?: 'pdf';
        $this->sendPdf($document['url'], Str::slug($document['name']).'.'.$extension, Str::headline($document['name']));
    }

    private function askUpload(): void
    {
        $this->session['step'] = 'upload';
        $this->say("Send the document as a photo or a PDF. Add a caption with its name, for example *RC copy*.\n\n*0* Back");
    }

    /** @param  array{id: string, mimetype: string, filename: ?string, size: int}|null  $media */
    private function upload(string $caption, ?array $media): void
    {
        if ($caption === '0' && ! $media) {
            $this->showLoan($this->session['loan']['id']);

            return;
        }
        if (! $media) {
            $this->say('Send the document as a photo or a PDF, or *0* to go back.');

            return;
        }
        $file = app(WhatsappGateway::class)->media($media['id']);
        if (! $file) {
            $this->say('That file did not come through. Send it again.');

            return;
        }
        $name = $caption !== '' ? mb_substr($caption, 0, 100) : ($file['filename'] ?: 'WhatsApp document');
        $filename = $file['filename'] ?: Str::slug($name).'.'.(str_contains($file['mimetype'], 'pdf') ? 'pdf' : 'jpg');
        $response = $this->authed(fn (PendingRequest $request) => $request->attach('file', $file['contents'], $filename))
            ?->post("/api/loans/{$this->session['loan']['id']}/documents", ['document_type' => 'other', 'document_name' => $name]);
        if (! $response) {
            return;
        }
        $this->say("✅ Uploaded *{$name}* to loan file {$this->session['loan']['number']}.\n\nSend another document, or *0* to go back.");
    }

    // Payment applications

    private function findPayments(string $search, ?string $loanId = null, ?array $statuses = null): void
    {
        $response = $this->authed()?->get('/api/payments/applications');
        if (! $response) {
            return;
        }
        $needle = Str::lower(preg_replace('/\s+/', '', $search));
        $payments = collect($response->json('data', $response->json()) ?? [])
            ->filter(fn (array $p) => $statuses !== null
                ? in_array($p['status'] ?? null, $statuses, true)
                : ($loanId !== null
                ? (string) ($p['loan_id'] ?? '') === $loanId
                : collect(['loan_number', 'vehicle_number', 'applicant_name', 'customer_name', 'beneficiary_name', 'id'])
                    ->contains(fn (string $field) => str_contains(Str::lower(preg_replace('/\s+/', '', (string) ($p[$field] ?? ''))), $needle))))
            ->take(self::LIST_LIMIT)->values();
        if ($payments->isEmpty() && $statuses !== null) {
            $this->menu('🎉 Nothing is waiting for you right now.');

            return;
        }
        if ($payments->isEmpty()) {
            $this->say(($loanId ? 'No payment applications on this file.' : "No payment application found for \"{$search}\".")."\n\n*0* Back");
            $this->session['step'] = $loanId ? 'loan' : 'find-payment';

            return;
        }
        $this->session['step'] = 'payments';
        $this->session['list'] = $payments->pluck('id')->map(fn ($id) => (string) $id)->all();
        $this->say(($statuses !== null ? '✅ *Waiting for you*' : '*Payment applications*')."\n".$payments->map(fn (array $p, int $i) => ($i + 1).'. '.collect([
            $p['loan_number'] ?? null, $p['beneficiary_name'] ?? $p['applicant_name'] ?? null,
            isset($p['amount']) ? $this->money($p['amount']) : null, isset($p['status']) ? Str::headline((string) $p['status']) : null,
        ])->filter()->implode(' · '))->implode("\n")."\n\nReply with a number to open one. *0* Back");
    }

    /** The dashboard numbers for this user; the backend limits them to what the role may see. */
    private function summary(): void
    {
        $response = $this->authed()?->get('/api/dashboard/stats');
        if (! $response) {
            return;
        }
        $stats = (array) $response->json('stats', []);
        $lines = [
            '📁 Loan files: *'.($stats['totalLoans'] ?? 0).'* · active *'.($stats['activeLoans'] ?? 0).'*',
            '💰 Disbursed: *'.$this->money($stats['totalDisbursed'] ?? 0).'*',
            ...(($stats['pendingCommissions'] ?? 0) > 0 ? ['⏳ Pending commissions: *'.$this->money($stats['pendingCommissions']).'*'] : []),
        ];
        if (in_array(strtolower($this->session['role'] ?? ''), ['accountant', 'accounts'], true)) {
            $accounts = (array) $this->authed()?->get('/api/payments/stats/accountant')?->json();
            $lines[] = "\n🧾 *Accounts*\nVoucher to make: *".($accounts['waiting_for_voucher'] ?? 0).'*'
                ."\nUTR to add: *".($accounts['waiting_for_utr'] ?? 0).'*'
                ."\nProof to upload: *".($accounts['waiting_for_proof'] ?? 0).'*';
        }
        $byStatus = collect($response->json('loansByStatus', []))->sortByDesc('count')->take(6)
            ->map(fn (array $row) => '• '.Str::headline((string) ($row['status'] ?? '')).': '.($row['count'] ?? 0));
        $this->say("📊 *My summary*\n\n".implode("\n", $lines).($byStatus->isEmpty() ? '' : "\n\n*Files by status*\n".$byStatus->implode("\n"))."\n\n*0* Menu");
    }

    private function paymentsOfLoan(array $loan): void
    {
        $this->findPayments('', $loan['id']);
    }

    private function showPayment(string $id): void
    {
        $response = $this->authed()?->get("/api/payments/applications/{$id}");
        if (! $response) {
            return;
        }
        $payment = $response->json('data', $response->json());
        $this->session['step'] = 'payment';
        $this->session['payment'] = $id;
        $this->say("💸 *Payment application {$id}*\n\n".$this->lines([
            'Loan number' => $payment['loan_number'] ?? null,
            'Type' => isset($payment['payment_type']) ? Str::headline((string) $payment['payment_type']) : null,
            'Amount' => isset($payment['amount']) ? $this->money($payment['amount']) : null,
            'Beneficiary' => $payment['beneficiary_name'] ?? null,
            'Bank' => trim(($payment['bank_name'] ?? '').' '.(isset($payment['account_number']) ? '••'.substr((string) $payment['account_number'], -4) : '')) ?: null,
            'Status' => isset($payment['status']) ? Str::headline((string) $payment['status']) : null,
            'UTR' => $payment['utr_number'] ?? null,
        ])."\n\n*Reply with a number*\n*1* Payment PDF\n*2* All fields".($this->isApprover() ? "\n*3* Approve\n*4* Reject\n*5* Send back" : '')."\n*0* Back");
    }

    /** Roles the backend lets act on payment applications; it still checks the stage and the branch. */
    private function isApprover(): bool
    {
        return in_array(strtolower($this->session['role'] ?? ''), ['super_admin', 'admin', 'rbm', 'di', 'insurance_manager', 'accountant', 'accounts'], true);
    }

    private function askPaymentAction(string $action): void
    {
        $this->session['step'] = 'payment-action';
        $this->session['action'] = $action;
        $label = ['approve' => 'approve', 'reject' => 'reject', 'send_back' => 'send back'][$action];
        $this->say("To *{$label}* payment application {$this->session['payment']}, send your remarks now. Your message confirms it.\n\n*0* Cancel");
    }

    private function paymentAction(string $remarks): void
    {
        $action = $this->session['action'] ?? null;
        unset($this->session['action']);
        if ($remarks === '0' || ! $action) {
            $this->showPayment($this->session['payment']);

            return;
        }
        $this->session['step'] = 'payment';
        $response = $this->authed()?->post("/api/payments/applications/{$this->session['payment']}/manager-action", ['action' => $action, 'remarks' => mb_substr($remarks, 0, 1000)]);
        if (! $response) {
            return;
        }
        $this->say('✅ Done: '.str_replace('_', ' ', $action)." on payment application {$this->session['payment']}.");
        $this->showPayment($this->session['payment']);
    }

    /** Every filled field of a record, as the backend returns it for this user's role. */
    private function fullDetails(string $path, string $title): void
    {
        $response = $this->authed()?->get($path);
        if (! $response) {
            return;
        }
        $record = (array) $response->json('data', $response->json());
        $hidden = '/(^id$|_id$|password|token|secret|otp|_url$|^created_by|^updated_by)/i';
        $lines = collect($record)
            ->filter(fn ($value, $key) => is_scalar($value) && filled($value) && ! preg_match($hidden, (string) $key))
            ->map(fn ($value, $key) => '*'.Str::headline((string) $key).':* '.$this->value((string) $key, $value));
        $this->say(Str::limit($title."\n\n".$lines->implode("\n"), 3800)."\n\nThe options above still work. Send *menu* for the main menu.");
    }

    private function paymentChoice(string $text): void
    {
        match ($text) {
            '1' => $this->sendPdf("/api/pdf/payment/{$this->session['payment']}", "Payment-{$this->session['payment']}.pdf", "Payment application {$this->session['payment']}"),
            '2' => $this->fullDetails("/api/payments/applications/{$this->session['payment']}", "📋 *Payment application {$this->session['payment']}: all fields*"),
            '3' => $this->isApprover() ? $this->askPaymentAction('approve') : $this->say('Pick a number from the list.'),
            '4' => $this->isApprover() ? $this->askPaymentAction('reject') : $this->say('Pick a number from the list.'),
            '5' => $this->isApprover() ? $this->askPaymentAction('send_back') : $this->say('Pick a number from the list.'),
            '0' => $this->menuChoice('2'),
            default => $this->say('Pick a number from the list, or *0* to go back.'),
        };
    }

    // RC and challans

    private function rcSearch(string $vehicle): void
    {
        $vehicle = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $vehicle));
        $response = $this->authed()?->post('/api/external/surepass/rc-full', ['id_number' => $vehicle]);
        if (! $response) {
            return;
        }
        $rc = $response->json('data', $response->json());
        $this->say("🚗 *{$vehicle}*\n".$this->lines([
            'Owner' => $rc['owner_name'] ?? null,
            'Vehicle' => trim(($rc['maker_description'] ?? '').' '.($rc['maker_model'] ?? '')) ?: null,
            'Fuel' => $rc['fuel_type'] ?? null,
            'Registered' => $rc['registration_date'] ?? null,
            'RTO' => $rc['registered_at'] ?? null,
            'Financer' => $rc['financer'] ?? null,
            'Insurance up to' => $rc['insurance_upto'] ?? null,
            'Fitness up to' => $rc['fit_up_to'] ?? null,
            'RC status' => $rc['rc_status'] ?? null,
        ])."\n\nSend another vehicle number, or *0* for the menu.");
    }

    private function challanCheck(string $vehicle): void
    {
        $vehicle = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $vehicle));
        // The challan service also needs the chassis and engine numbers: take them from the RC (cached by the backend).
        $rc = $this->authed()?->post('/api/external/surepass/rc-full', ['id_number' => $vehicle]);
        if (! $rc) {
            return;
        }
        $chassis = $rc->json('data.vehicle_chasi_number') ?? $rc->json('data.chassis_number');
        $engine = $rc->json('data.vehicle_engine_number') ?? $rc->json('data.engine_number');
        if (blank($chassis) || blank($engine)) {
            $this->say("The RC for {$vehicle} has no chassis or engine number, so challans can't be checked.\n\n*0* Back");

            return;
        }
        $response = $this->authed()?->post('/api/external/surepass/challan', ['rc_number' => $vehicle, 'chassis_number' => $chassis, 'engine_number' => $engine]);
        if (! $response) {
            return;
        }
        $data = $response->json('data', $response->json());
        $challans = collect($data['challan_details'] ?? $data['challans'] ?? (array_is_list((array) $data) ? $data : []))->take(15);
        $this->say($challans->isEmpty()
            ? "🚦 *{$vehicle}*\nNo challans found.\n\nSend another vehicle number, or *0* for the menu."
            : "🚦 *{$vehicle}*: {$challans->count()} challan(s)\n".$challans->map(fn ($c, int $i) => ($i + 1).'. '.collect([
                $c['challan_date'] ?? $c['date'] ?? null, isset($c['amount']) ? $this->money($c['amount']) : null,
                $c['offense_details'] ?? $c['offence'] ?? null, $c['challan_status'] ?? $c['status'] ?? null,
            ])->filter()->implode(' · '))->implode("\n")."\n\nSend another vehicle number, or *0* for the menu.");
    }

    // Free text: answered by the local Yogii model, which only chats and never sees the token.

    /** Normal chat with Yogii about anything, with the last few messages as memory. */
    private function askYogii(string $question): void
    {
        $history = array_slice($this->session['chat'] ?? [], -6);
        $name = $this->session['name'] ?? '';
        $reply = trim((string) $this->yogii([
            ['role' => 'system', 'content' => 'You are Yogii, a friendly, helpful assistant on WhatsApp'.($name ? ", chatting with {$name}" : '').'. Chat naturally about anything they want: answer questions, explain, help write messages, joke around. Reply in the language and style they write in (Hindi, Hinglish or English), short and to the point like a WhatsApp message. You also work for Mehar Advisory (vehicle loans): the bot looks up loan files, payments, RC, challans and CIBIL when they send a name, loan number or vehicle number. Never make up loan, payment or customer details.'],
            ...$history,
            ['role' => 'user', 'content' => mb_substr($question, 0, 1000)],
        ], ['num_predict' => 400]));
        if ($reply === '') {
            $this->say("I didn't catch that. Try again, or send *menu*.");

            return;
        }
        $this->session['chat'] = array_slice([...$history, ['role' => 'user', 'content' => mb_substr($question, 0, 500)], ['role' => 'assistant', 'content' => mb_substr($reply, 0, 1000)]], -6);
        $this->say($reply);
    }

    /** One call to the local Yogii model. Null without a local model or when it fails. */
    public static function yogii(array $messages, array $options, ?string $format = null, int $timeout = 120): ?string
    {
        $model = (string) AiSettings::current()->model;
        if (! str_starts_with($model, AiSettings::LOCAL_PREFIX)) {
            return null;
        }
        try {
            return (string) Http::timeout($timeout)->connectTimeout(10)->post('http://coolify-ollama:11434/api/chat', array_filter([
                'model' => substr($model, strlen(AiSettings::LOCAL_PREFIX)),
                'stream' => false,
                'think' => false,
                'keep_alive' => -1,
                'format' => $format,
                'options' => $options,
                'messages' => $messages,
            ], fn ($value) => $value !== null))->throw()->json('message.content');
        } catch (\Throwable) {
            return null;
        }
    }

    // CIBIL: view and download reports already pulled in the dashboard. Admins and managers only; no new pulls here.

    private function canSeeCibil(): bool
    {
        $role = strtolower($this->session['role'] ?? '');

        return in_array($role, ['super_admin', 'admin', 'company_admin', 'franchise_admin', 'manager', 'rbm'], true) || str_ends_with($role, '_manager');
    }

    private function creditReports(string $loanId): void
    {
        $response = $this->authed()?->get("/api/credit-reports/loan/{$loanId}");
        if (! $response) {
            return;
        }
        $reports = collect($response->json('data', $response->json()) ?? [])->take(10)->values();
        if ($reports->isEmpty()) {
            $this->say("No CIBIL report has been pulled for this file yet. Pull one from the dashboard.\n\n*0* Back");
            $this->session['step'] = 'cibil';
            $this->session['reports'] = [];

            return;
        }
        $this->session['step'] = 'cibil';
        $this->session['reports'] = $reports->map(fn (array $r) => $r['report_link'] ?? null)->all();
        $this->say("📊 *CIBIL reports: {$this->session['loan']['number']}*\n\n".$reports->map(fn (array $r, int $i) => '*'.($i + 1).'* '.collect([
            strtoupper((string) ($r['provider'] ?? 'CIBIL')),
            ($r['score'] ?? null) === 'FAILED' ? 'Failed' : (filled($r['score'] ?? null) ? 'Score '.$r['score'] : null),
            $r['customer_name'] ?? null,
            isset($r['created_at']) ? $this->value('created_at', $r['created_at']) : null,
            isset($r['created_by_name']) ? 'by '.$r['created_by_name'] : null,
        ])->filter()->implode(' · '))->implode("\n")."\n\nReply with a number to download that report. *0* Back");
    }

    private function creditReportChoice(string $text): void
    {
        if ($text === '0') {
            $this->showLoan($this->session['loan']['id']);

            return;
        }
        $index = ctype_digit($text) ? (int) $text - 1 : -1;
        if (! array_key_exists($index, $this->session['reports'] ?? [])) {
            $this->say('Reply with a number from the list, or *0* to go back.');

            return;
        }
        $link = $this->session['reports'][$index];
        if (blank($link)) {
            $this->say('That report has no PDF. Pick another, or *0* to go back.');

            return;
        }
        $this->sendPdf($link, "CIBIL-{$this->session['loan']['number']}-".($index + 1).'.pdf', "CIBIL report, loan file {$this->session['loan']['number']}");
    }

    // Files

    private function sendPdf(string $path, string $filename, string $caption): void
    {
        // The user's token goes only to the Mehar backend: links elsewhere are fetched without it.
        $foreign = preg_match('#^https?://#i', $path) && parse_url($path, PHP_URL_HOST) !== parse_url((string) $this->apiUrl, PHP_URL_HOST);
        $response = $foreign
            ? Http::timeout(90)->get($path)
            : $this->authed(fn (PendingRequest $request) => $request->accept('*/*'))?->get($path);
        if (! $response || ! $response->successful()) {
            $response && $this->say("That file could not be downloaded.\n\n*0* Back");

            return;
        }
        $this->replies[] = ['text' => $caption, 'file' => $response->body(), 'filename' => $filename, 'mimetype' => $response->header('Content-Type') ?: 'application/pdf'];
    }

    // Helpers

    private function api(): PendingRequest
    {
        return Http::baseUrl((string) $this->apiUrl)->acceptJson()->timeout(90)->connectTimeout(10);
    }

    /** A request with the user's token. Null (with a reply already said) when the backend refused it. */
    private function authed(?\Closure $tap = null): ?object
    {
        $request = $this->api()->withToken(Crypt::decryptString($this->session['token']));
        if ($tap) {
            $request = $tap($request);
        }

        return new class($request, $this)
        {
            public function __construct(private PendingRequest $request, private MeharBot $bot) {}

            public function __call(string $method, array $arguments): ?Response
            {
                return $this->bot->checked($this->request->{$method}(...$arguments));
            }
        };
    }

    /** @internal Used by authed(): turns backend errors into a reply. */
    public function checked(Response $response): ?Response
    {
        if ($response->status() === 401) {
            $this->forget('Your login has expired. Send *login* to log in again.');

            return null;
        }
        if (! $response->successful()) {
            $this->say(($response->status() === 403 ? "You don't have access to this." : 'That did not work: '.$this->error($response))."\n\n*0* Back");

            return null;
        }

        return $response;
    }

    private function error(Response $response): string
    {
        return Str::limit((string) ($response->json('error') ?? $response->json('message') ?? 'error '.$response->status()), 200);
    }

    private function money(mixed $amount): string
    {
        // Indian grouping: 5,00,000.
        $digits = (string) round(abs((float) $amount));
        $head = substr($digits, 0, -3);

        return '₹'.((float) $amount < 0 ? '-' : '').($head !== '' ? preg_replace('/\B(?=(\d{2})+$)/', ',', $head).',' : '').substr($digits, -3);
    }

    /** @param  array<string, mixed>  $fields */
    private function lines(array $fields): string
    {
        return collect($fields)->filter(fn ($value) => filled($value))->map(fn ($value, string $label) => "*{$label}:* {$value}")->implode("\n");
    }

    /** Options are written as "*1* Label" at the start of a line and shown like the buttons of a WhatsApp template. */
    private function say(string $text): void
    {
        $this->replies[] = preg_replace('/^\*(\d)\* /mu', "\$1\u{FE0F}\u{20E3} ", $text);
    }

    private function forget(string $reply): void
    {
        $this->session = [];
        Cache::forget(self::key($this->number));
        $this->say($reply);
    }

    private function save(): void
    {
        if ($this->session !== []) {
            Cache::put(self::key($this->number), $this->session, now()->addHours(self::SESSION_HOURS));
        }
    }
}
