<?php

namespace App\Console\Commands;

use App\Helpers\CustomEmailValidator;
use App\Mail\ForwardEmail;
use App\Mail\ReplyToEmail;
use App\Mail\SendFromEmail;
use App\Models\Alias;
use App\Models\Domain;
use App\Models\EmailData;
use App\Models\OutboundMessage;
use App\Models\Username;
use App\Notifications\DisallowedReplySendAttempt;
use App\Notifications\FailedDeliveryNotification;
use App\Notifications\NearBandwidthLimit;
use App\Notifications\SpamReplySendAttempt;
use App\Services\InboundEmailWebhookDispatcher;
use App\Services\UserRuleChecker;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use ParagonIE\ConstantTime\Base32;
use PhpMimeMailParser\Parser;
use Ramsey\Uuid\Uuid;

class ReceiveEmail extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'anonaddy:receive-email
                            {file=stream : The file of the email}
                            {--sender= : The sender of the email}
                            {--recipient=* : The recipient of the email}
                            {--local_part=* : The local part of the recipient}
                            {--extension=* : The extension of the local part of the recipient}
                            {--domain=* : The domain of the recipient}
                            {--size= : The size of the email in bytes}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Receive email from postfix pipe';

    /**
     * Postfix pipe status for a temporary failure. Any other non-zero status bounces.
     */
    public const POSTFIX_TEMPFAIL = 75;

    protected $parser;

    protected $senderFrom;

    protected bool $hasMultipleFromAddresses = false;

    protected $size;

    protected $rawEmail;

    protected $user;

    protected $alias;

    protected $inboundAlias;

    /**
     * Create a new command instance.
     *
     * @return void
     */
    public function __construct()
    {
        parent::__construct();
    }

    /**
     * Execute the console command.
     *
     * @return mixed
     */
    public function handle()
    {
        try {
            $this->exitIfFromSelf();

            $inboundAliases = $this->getInboundAliases();

            $file = $this->argument('file');

            $this->parser = $this->getParser($file);
            $this->senderFrom = $this->getSenderFrom();

            $inboundAliasCount = $inboundAliases->where('domain', '!=', 'unsubscribe.'.config('anonaddy.domain'))->count();

            $this->size = $this->option('size') / ($inboundAliasCount ? $inboundAliasCount : 1);

            foreach ($inboundAliases as $inboundAlias) {

                $this->inboundAlias = $inboundAlias;
                // Check if VERP bounce
                if (substr($this->inboundAlias['email'], 0, 2) === 'b_') {
                    if ($outboundMessageId = $this->getIdFromVerp($this->inboundAlias['email'])) {
                        // Is a valid bounce
                        $outboundMessage = OutboundMessage::with(['user', 'alias', 'recipient'])->find($outboundMessageId);

                        if (is_null($outboundMessage)) {
                            // Must have been more than 7 days
                            Log::info('VERP outboundMessage not found');

                            exit(0);
                        }

                        $bouncedAlias = $outboundMessage->alias;

                        // If already bounced then forward to the user instead
                        if (! $outboundMessage->bounced) {
                            $this->handleBounce($outboundMessage);
                        }

                        if (in_array(strtolower($this->parser->getHeader('Auto-Submitted')), ['auto-replied', 'auto-generated']) && ! in_array($outboundMessage->email_type, ['R', 'S'])) {
                            Log::info('VERP auto-response to forward/notification, username: '.$outboundMessage->user?->username.' outboundMessageID: '.$outboundMessageId);

                            exit(0);
                        }

                        // If it is a notification then there is no alias so exit and log, may be an auto-reply to a notification.
                        if (is_null($bouncedAlias)) {
                            Log::info('VERP previously bounced/auto-response to notification, username: '.$outboundMessage->user?->username.' outboundMessageID: '.$outboundMessageId);

                            exit(0);
                        }

                        // If it is not a bounce (could be auto-reply) then redirect to alias
                        $this->inboundAlias['email'] = $bouncedAlias->email;
                        $this->inboundAlias['local_part'] = $bouncedAlias->local_part;
                        $this->inboundAlias['domain'] = $bouncedAlias->domain;
                    }
                }

                // If a bounce that doesn't originate from this server, then we don't want to forward them (potential backscatter)
                if ($this->option('sender') === 'MAILER-DAEMON' && Str::startsWith(strtolower($this->parser->getHeader('Content-Type')), 'multipart/report') && ! isset($outboundMessage)) {

                    exit(0);
                }

                // First determine if the alias already exists in the database
                if ($this->alias = Alias::firstWhere('email', $this->inboundAlias['local_part'].'@'.$this->inboundAlias['domain'])) {
                    $this->user = $this->alias->user;

                    if ($this->alias->aliasable_id) {
                        $aliasable = $this->alias->aliasable;
                    }
                } else {
                    // Does not exist, must be a standard, username or custom domain alias
                    $parentDomain = collect(config('anonaddy.all_domains'))
                        ->filter(function ($name) {
                            return Str::endsWith($this->inboundAlias['domain'], '.'.$name);
                        })
                        ->first();

                    if (! empty($parentDomain)) {
                        // It is standard or username alias
                        $subdomain = substr($this->inboundAlias['domain'], 0, strrpos($this->inboundAlias['domain'], '.'.$parentDomain)); // e.g. johndoe

                        if ($subdomain === 'unsubscribe') {
                            $this->handleUnsubscribe();

                            continue;
                        }

                        // Check if this is an username or standard alias
                        if (! empty($subdomain)) {
                            $username = Username::where('username', $subdomain)->first();
                            $this->user = $username->user;
                            $aliasable = $username;
                        }
                    } else {
                        // It is a custom domain
                        if ($customDomain = Domain::where('domain', $this->inboundAlias['domain'])->first()) {
                            $this->user = $customDomain->user;
                            $aliasable = $customDomain;
                        }
                    }

                    if (! isset($this->user) && ! empty(config('anonaddy.admin_username'))) {
                        $this->user = Username::where('username', config('anonaddy.admin_username'))->first()?->user;
                    }
                }

                // If there is still no user or the user has no verified default recipient then continue.
                if (! isset($this->user) || ! $this->user->hasVerifiedDefaultRecipient()) {
                    continue;
                }

                $this->checkBandwidthLimit();

                $this->checkRateLimit();

                // Check whether this email is a reply/send from or a new email to be forwarded.
                $destination = Str::replaceLast('=', '@', $this->inboundAlias['extension']);
                $validEmailDestination = false;

                if (CustomEmailValidator::isValid($destination)) {
                    $validEmailDestination = $destination;
                }

                if ($validEmailDestination && ! $this->hasMultipleFromAddresses) {
                    $verifiedRecipient = $this->user->getVerifiedRecipientByEmail($this->senderFrom);
                } else {
                    $verifiedRecipient = null;
                }

                if ($verifiedRecipient?->can_reply_send) {
                    // Check if the Dmarc allow or spam headers are present from Rspamd
                    if (! $this->parser->getHeader('X-AnonAddy-Dmarc-Allow')) {
                        // Notify user and exit
                        $verifiedRecipient->notify(new SpamReplySendAttempt($this->inboundAlias, $this->senderFrom, $this->parser->getHeader('X-AnonAddy-Authentication-Results')));

                        exit(0);
                    }

                    // If the alias has toggle on "Only allow recipients directly attached to this alias to reply/send" then check if verifiedRecipient is directly attached to the alias
                    if ($this->alias?->attached_recipients_only) {
                        if (! $this->alias->verifiedRecipients()->pluck('recipients.id')->contains($verifiedRecipient->id)) {
                            $verifiedRecipient->notify(new DisallowedReplySendAttempt($this->inboundAlias, $this->senderFrom, $this->parser->getHeader('X-AnonAddy-Authentication-Results')));

                            exit(0);
                        }
                    }

                    if ($this->parser->getHeader('In-Reply-To') && $this->alias) {

                        // Quarantine high spam scoring emails from Rspamd
                        if ($this->parser->getHeader('X-AnonAddy-Should-Quarantine')) {
                            $this->handleQuarantine('R');
                        }

                        $this->handleReply($validEmailDestination, $verifiedRecipient);
                    } else {

                        // Quarantine high spam scoring emails from Rspamd
                        if ($this->parser->getHeader('X-AnonAddy-Should-Quarantine')) {
                            $this->handleQuarantine('S');
                        }

                        $this->handleSendFrom($aliasable ?? null, $validEmailDestination, $verifiedRecipient);
                    }
                } elseif ($verifiedRecipient?->can_reply_send === false) {
                    // Notify user that they have not allowed this recipient to reply and send from aliases
                    $verifiedRecipient->notify(new DisallowedReplySendAttempt($this->inboundAlias, $this->senderFrom, $this->parser->getHeader('X-AnonAddy-Authentication-Results')));

                    exit(0);
                } else {

                    // Quarantine high spam scoring emails from Rspamd
                    if ($this->parser->getHeader('X-AnonAddy-Should-Quarantine')) {
                        $this->handleQuarantine('F');
                    }

                    $this->handleForward($aliasable ?? null);
                }
            }
        } catch (\Throwable $e) {
            $this->error('4.3.0 An error has occurred, please try again later.');

            report($e);

            Log::channel('single')->info('ERROR RECEIVE EMAIL', ['inboundAlias' => $this->inboundAlias ?? null]);

            return self::POSTFIX_TEMPFAIL;
        }
    }

    protected function handleUnsubscribe()
    {
        $alias = Alias::find($this->inboundAlias['local_part']);

        if ($alias && $alias->user->isVerifiedRecipient($this->senderFrom) && $this->parser->getHeader('X-AnonAddy-Dmarc-Allow')) {
            $alias->deactivate();
        }
    }

    protected function handleReply($destination, $verifiedRecipient)
    {
        $emailData = new EmailData($this->parser, $this->option('sender'), $this->size, 'R');

        // Check user rules and get rule IDs that have satisfied conditions
        $ruleIdsAndActions = UserRuleChecker::getRuleIdsAndActionsForReplies($this->user, $emailData, $this->alias);
        $ruleIds = null;

        if (! empty($ruleIdsAndActions)) {
            if (UserRuleChecker::shouldBlockEmail($ruleIdsAndActions)) {
                UserRuleChecker::applyAliasActionsFromRules($ruleIdsAndActions, $this->user, $this->alias, false);
                $this->alias->increment('emails_blocked', 1, ['last_blocked' => now()]);
                UserRuleChecker::applyDeleteAliasActionFromRules($ruleIdsAndActions, $this->user, $this->alias);
                $this->storeRuleFailedDelivery(false, 'Email blocked because one of your rules was applied', 'R');

                exit(0);
            }

            if (UserRuleChecker::shouldQuarantineEmail($ruleIdsAndActions)) {
                UserRuleChecker::applyAliasActionsFromRules($ruleIdsAndActions, $this->user, $this->alias, false);
                $this->alias->increment('emails_blocked', 1, ['last_blocked' => now()]);
                UserRuleChecker::applyDeleteAliasActionFromRules($ruleIdsAndActions, $this->user, $this->alias);
                $this->storeRuleFailedDelivery(true, 'Email quarantined because one of your rules was applied', 'R');

                exit(0);
            }

            $ruleIds = array_keys($ruleIdsAndActions);
            UserRuleChecker::applyAliasActionsFromRules($ruleIdsAndActions, $this->user, $this->alias);
            $this->queueInboundEmailWebhooks($ruleIdsAndActions, $emailData, 'R');
        }

        $message = new ReplyToEmail($this->user, $this->alias, $verifiedRecipient, $emailData, $ruleIds, [$destination]);

        Mail::to($destination)->queue($message);
    }

    protected function handleSendFrom($aliasable, $destination, $verifiedRecipient)
    {
        if (is_null($this->alias)) {
            $this->alias = $this->user->aliases()->create([
                'email' => $this->inboundAlias['local_part'].'@'.$this->inboundAlias['domain'],
                'local_part' => $this->inboundAlias['local_part'],
                'domain' => $this->inboundAlias['domain'],
                'aliasable_id' => $aliasable?->id,
                'aliasable_type' => $aliasable ? 'App\\Models\\'.class_basename($aliasable) : null,
                'description' => 'Created automatically by catch-all',
            ]);

            // Hydrate all alias fields
            $this->alias->refresh();
            $isNewAlias = true;
        }

        $emailData = new EmailData($this->parser, $this->option('sender'), $this->size, 'S');

        // Check user rules and get rule IDs that have satisfied conditions
        $ruleIdsAndActions = UserRuleChecker::getRuleIdsAndActionsForSends($this->user, $emailData, $this->alias, $isNewAlias ?? false);
        $ruleIds = null;

        if (! empty($ruleIdsAndActions)) {
            if (UserRuleChecker::shouldBlockEmail($ruleIdsAndActions)) {
                // If it is a new alias that has been created on the fly, delete it.
                if ($isNewAlias ?? false) {
                    $this->alias->forceDelete();
                } else {
                    UserRuleChecker::applyAliasActionsFromRules($ruleIdsAndActions, $this->user, $this->alias, false);
                    $this->alias->increment('emails_blocked', 1, ['last_blocked' => now()]);
                    UserRuleChecker::applyDeleteAliasActionFromRules($ruleIdsAndActions, $this->user, $this->alias);
                }

                $this->storeRuleFailedDelivery(false, 'Email blocked because one of your rules was applied', 'S');

                exit(0);
            }

            if (UserRuleChecker::shouldQuarantineEmail($ruleIdsAndActions)) {
                UserRuleChecker::applyAliasActionsFromRules($ruleIdsAndActions, $this->user, $this->alias, false);
                if (! ($isNewAlias ?? false)) {
                    $this->alias->increment('emails_blocked', 1, ['last_blocked' => now()]);
                }
                UserRuleChecker::applyDeleteAliasActionFromRules($ruleIdsAndActions, $this->user, $this->alias);

                $this->storeRuleFailedDelivery(true, 'Email quarantined because one of your rules was applied', 'S');

                exit(0);
            }

            $ruleIds = array_keys($ruleIdsAndActions);
            UserRuleChecker::applyAliasActionsFromRules($ruleIdsAndActions, $this->user, $this->alias);
            $this->queueInboundEmailWebhooks($ruleIdsAndActions, $emailData, 'S');
        }

        $message = new SendFromEmail($this->user, $this->alias, $verifiedRecipient, $emailData, $ruleIds, [$destination]);

        Mail::to($destination)->queue($message);
    }

    protected function handleForward($aliasable)
    {
        if (is_null($this->alias)) {
            // This is a new alias
            $this->alias = new Alias([
                'email' => $this->inboundAlias['local_part'].'@'.$this->inboundAlias['domain'],
                'local_part' => $this->inboundAlias['local_part'],
                'domain' => $this->inboundAlias['domain'],
                'aliasable_id' => $aliasable?->id,
                'aliasable_type' => $aliasable ? 'App\\Models\\'.class_basename($aliasable) : null,
                'description' => 'Created automatically by catch-all',
            ]);

            if ($this->user->hasExceededNewAliasLimit()) {
                $this->error('4.2.1 New aliases per hour limit exceeded for user.');

                exit(1);
            }

            if ($this->inboundAlias['extension'] !== '') {
                $this->alias->extension = $this->inboundAlias['extension'];

                $keys = explode('.', $this->inboundAlias['extension']);

                $recipientIds = $this->user
                    ->recipients()
                    ->select(['id', 'email_verified_at'])
                    ->oldest()
                    ->get()
                    ->filter(function ($item, $key) use ($keys) {
                        return in_array($key + 1, $keys) && ! is_null($item['email_verified_at']);
                    })
                    ->pluck('id')
                    ->take(10)
                    ->toArray();
            }

            $this->user->aliases()->save($this->alias);

            // Hydrate all alias fields
            $this->alias->refresh();

            if (isset($recipientIds)) {
                $this->alias->recipients()->sync($recipientIds);
            }

            $isNewAlias = true;
        }

        $emailData = new EmailData($this->parser, $this->option('sender'), $this->size);

        // Check user rules and get rule IDs that have satisfied conditions
        $ruleIdsAndActions = UserRuleChecker::getRuleIdsAndActionsForForwards($this->user, $emailData, $this->alias, $isNewAlias ?? false);
        $ruleIds = null;

        $recipientsToForwardTo = $this->alias->verifiedRecipientsOrDefault();

        if (! empty($ruleIdsAndActions)) {
            UserRuleChecker::applyBlocklistActionsFromRules($ruleIdsAndActions, $this->user, $emailData->sender);

            if (UserRuleChecker::shouldBlockEmail($ruleIdsAndActions)) {
                // If it is a new alias that has been created on the fly, delete it.
                if ($isNewAlias ?? false) {
                    $this->alias->forceDelete();
                } else {
                    UserRuleChecker::applyAliasActionsFromRules($ruleIdsAndActions, $this->user, $this->alias, false);
                    $this->alias->increment('emails_blocked', 1, ['last_blocked' => now()]);
                    UserRuleChecker::applyDeleteAliasActionFromRules($ruleIdsAndActions, $this->user, $this->alias);
                }

                $this->storeRuleFailedDelivery(false, 'Email blocked because one of your rules was applied', 'F');

                exit(0);
            }

            if (UserRuleChecker::shouldQuarantineEmail($ruleIdsAndActions)) {
                UserRuleChecker::applyAliasActionsFromRules($ruleIdsAndActions, $this->user, $this->alias, false);
                if (! ($isNewAlias ?? false)) {
                    $this->alias->increment('emails_blocked', 1, ['last_blocked' => now()]);
                }
                UserRuleChecker::applyDeleteAliasActionFromRules($ruleIdsAndActions, $this->user, $this->alias);

                $this->storeRuleFailedDelivery(true, 'Email quarantined because one of your rules was applied', 'F');

                exit(0);
            }

            $ruleIds = array_keys($ruleIdsAndActions);
            UserRuleChecker::applyAliasActionsFromRules($ruleIdsAndActions, $this->user, $this->alias);

            $forwardToRecipientIds = UserRuleChecker::getRecipientIdsToForwardToFromRuleIdsAndActions($ruleIdsAndActions);

            if (! empty($forwardToRecipientIds)) {
                $ruleRecipients = $this->user->verifiedRecipients()->whereIn('id', $forwardToRecipientIds)->get();
                if ($ruleRecipients->isNotEmpty()) {
                    $recipientsToForwardTo = $ruleRecipients;
                }
            }

            $this->queueInboundEmailWebhooks($ruleIdsAndActions, $emailData, 'F');
        }

        $recipientsToForwardTo->each(function ($aliasRecipient) use ($emailData, $ruleIds) {
            $message = (new ForwardEmail($this->alias, $emailData, $aliasRecipient, false, $ruleIds, $this->inboundAlias['email']));

            Mail::to($aliasRecipient->email)->queue($message);
        });
    }

    /**
     * Queue one webhook per distinct URL after the message is accepted.
     * Block and quarantine exits return before this runs. The dispatcher also skips those actions.
     */
    protected function queueInboundEmailWebhooks(array $ruleIdsAndActions, EmailData $emailData, string $emailType): void
    {
        if ($this->alias === null || $this->user === null) {
            return;
        }

        app(InboundEmailWebhookDispatcher::class)->queue(
            $this->user,
            $this->alias,
            $emailData,
            $ruleIdsAndActions,
            $emailType,
        );
    }

    protected function handleQuarantine($emailType)
    {
        $failedDeliveryId = Uuid::uuid4();

        // Store the undelivered message if enabled by user.
        if ($this->user->store_failed_deliveries) {
            $isStored = Storage::disk('s3-fds')->put("{$failedDeliveryId}.eml", $this->trimInboundEmailForStorage($this->getInboundEmailRaw()));
        }

        $recipient = $this->alias ? $this->alias->verifiedRecipientsOrDefault()->first() : null;
        $quarantineReason = trim((string) $this->parser->getHeader('X-AnonAddy-Quarantine-Reason'));
        if ($quarantineReason === '') {
            $quarantineReason = '5.7.1 Spam message quarantined by addy.io';
        }

        $failedDelivery = $this->user->failedDeliveries()->create([
            'id' => $failedDeliveryId,
            'recipient_id' => $recipient->id ?? null,
            'alias_id' => $this->alias->id ?? null,
            'is_stored' => $isStored ?? false,
            'quarantined' => true,
            'bounce_type' => 'spam',
            'remote_mta' => gethostname(),
            'sender' => $this->senderFrom ?? null,
            'destination' => $this->inboundAlias['email'],
            'email_type' => $emailType,
            'status' => '5.7.1',
            'code' => Str::limit($quarantineReason, 255),
            'attempted_at' => now(),
        ]);

        $notifiable = $recipient?->email_verified_at ? $recipient : $this->user?->defaultRecipient;

        // Notify user of failed delivery
        if ($notifiable?->email_verified_at && $this->user?->shouldReceiveFailedDeliveryNotification(true)) {

            $notifiable->notify((new FailedDeliveryNotification($this->alias->email ?? null, $this->senderFrom ?? null, $this->parser->getHeader('subject') ?? null, $failedDelivery?->is_stored, $this->user?->store_failed_deliveries, $recipient?->email, true, $this->parser->getHeader('X-AnonAddy-Authentication-Results'), $failedDelivery?->remote_mta)));
        }

        exit(0);
    }

    protected function storeRuleFailedDelivery(bool $quarantined, string $reason, string $emailType = 'IR'): void
    {
        $failedDeliveryId = Uuid::uuid4();
        $isStored = false;

        if ($quarantined && $this->user->store_failed_deliveries) {
            $isStored = Storage::disk('s3-fds')->put("{$failedDeliveryId}.eml", $this->trimInboundEmailForStorage($this->getInboundEmailRaw()));
        }

        if (! $quarantined) {
            $irDedupeKey = hash('sha256', $this->user->id.'|'.($this->alias ? $this->alias->id : '').'|'.$this->senderFrom.'|'.now()->format('Y-m-d H:i:s'));
        }

        $recipient = $this->alias ? $this->alias->verifiedRecipientsOrDefault()->first() : null;

        $this->user->failedDeliveries()->create([
            'id' => $failedDeliveryId,
            'recipient_id' => $recipient->id ?? null,
            'alias_id' => $this->alias->id ?? null,
            'is_stored' => $isStored,
            'quarantined' => $quarantined,
            'bounce_type' => 'rule',
            'remote_mta' => gethostname(),
            'sender' => $this->senderFrom ?? null,
            'destination' => $this->inboundAlias['email'],
            'email_type' => $emailType,
            'ir_dedupe_key' => $irDedupeKey ?? null,
            'status' => '5.7.1',
            'code' => Str::limit($reason, 255),
            'attempted_at' => now(),
        ]);
    }

    protected function trimInboundEmailForStorage(string $email): string
    {
        // Remove X-Spamd-Result header (including the line ending, so no blank line remains)
        $email = preg_replace(
            '/X-Spamd-Result:.*?(?=\r?\n(?:[A-Za-z][A-Za-z0-9-]*:|\r?\n))\r?\n/s',
            '',
            $email
        );

        // Remove first line if it starts with "From " before storing
        $lines = explode(PHP_EOL, $email);
        if (! empty($lines) && Str::startsWith(trim($lines[0]), 'From ')) {
            array_shift($lines);
        }

        return implode(PHP_EOL, $lines);
    }

    protected function getInboundEmailRaw(): string
    {
        $email = $this->parser->getData();
        if (is_string($email) && $email !== '') {
            return $email;
        }

        if (is_string($this->rawEmail) && $this->rawEmail !== '') {
            return $this->rawEmail;
        }

        $file = $this->argument('file');
        if (is_string($file) && $file !== 'stream' && is_file($file)) {
            $content = file_get_contents($file);
            if (is_string($content) && $content !== '') {
                return $content;
            }
        }

        return '';
    }

    protected function handleBounce($outboundMessage)
    {
        // Collect the attachments
        $attachments = collect($this->parser->getAttachments());

        // Find the delivery report
        $deliveryReport = $attachments->filter(function ($attachment) {
            return $attachment->getContentType() === 'message/delivery-status';
        })->first();

        // Is not a bounce, may be an auto-reply so return
        if (! $deliveryReport) {
            return;
        }

        // Replies and sends expose the VERP address to the third party, so only trust a DSN with a null envelope sender
        if (in_array($outboundMessage->email_type, ['R', 'S'], true) && $this->option('sender') !== 'MAILER-DAEMON') {
            Log::info('Delivery Report from non-null sender', ['outboundMessage' => $outboundMessage->id, 'sender' => $this->option('sender')]);

            return;
        }

        // Mark the outboundMessage as bounced
        $outboundMessage->markAsBounced();

        $dsn = $this->parseDeliveryStatus($deliveryReport->getMimePartStr());

        // Get the bounced email address
        $bouncedEmailAddress = isset($dsn['Final-recipient']) ? trim(Str::after($dsn['Final-recipient'], ';')) : null;

        $remoteMta = isset($dsn['Remote-mta']) ? trim(Str::after($dsn['Remote-mta'], ';')) : '';

        if (isset($dsn['Diagnostic-code']) && isset($dsn['Status'])) {
            // Try to determine the bounce type, HARD, SPAM, SOFT
            $bounceType = $this->getBounceType($dsn['Diagnostic-code'], $dsn['Status']);

            $diagnosticCode = trim(Str::limit($dsn['Diagnostic-code'], 497));
        } else {
            $bounceType = null;
            $diagnosticCode = null;
        }

        // To sort '5.7.1 (delivery not authorized, message refused)' as status
        if ($status = $dsn['Status'] ?? null) {

            if (Str::length($status) > 5) {
                if (is_null($diagnosticCode)) {
                    $diagnosticCode = trim(Str::substr($status, 5, 497));
                }

                $status = trim(Str::substr($status, 0, 5));
            }
        }

        // Get the undelivered message
        $undeliveredMessage = $attachments->filter(function ($attachment) {
            return in_array($attachment->getContentType(), ['text/rfc822-headers', 'message/rfc822']);
        })->first();

        $undeliveredMessageHeaders = [];

        if ($undeliveredMessage) {
            $undeliveredMessageHeaders = $this->parseDeliveryStatus($undeliveredMessage->getMimePartStr());
        }

        // Get bounce user information
        $user = $outboundMessage->user;
        $alias = $outboundMessage->alias;
        $recipient = $outboundMessage->recipient;
        $emailType = $outboundMessage->getRawOriginal('email_type');

        if ($user) {
            $failedDeliveryId = Uuid::uuid4();

            if ($undeliveredMessage) {
                // Store the undelivered message if enabled by user. Do not store email verification notifications.
                if ($user->store_failed_deliveries && ! in_array($emailType, ['VR', 'VU'])) {
                    $isStored = Storage::disk('local')->put("{$failedDeliveryId}.eml", $this->trimUndeliveredMessage($undeliveredMessage->getMimePartStr()));
                }
            }

            if (isset($undeliveredMessageHeaders['X-anonaddy-resend'])) {
                $isResend = $undeliveredMessageHeaders['X-anonaddy-resend'] === 'Yes' ? true : false;
            } else {
                $isResend = false;
            }

            $failedDelivery = $user->failedDeliveries()->create([
                'id' => $failedDeliveryId,
                'recipient_id' => $recipient->id ?? null,
                'alias_id' => $alias->id ?? null,
                'is_stored' => $isStored ?? false,
                'resent' => $isResend, // If this is already a resend then do not allow further resend attempts
                'bounce_type' => $bounceType,
                'remote_mta' => $remoteMta ?? null,
                'sender' => $undeliveredMessageHeaders['X-anonaddy-original-sender'] ?? null,
                'destination' => $bouncedEmailAddress,
                'email_type' => $emailType,
                'status' => $status ?? null,
                'code' => $diagnosticCode,
                'attempted_at' => $outboundMessage->created_at,
            ]);

            // Check the aliases failed deliveries
            if ($alias) {
                // Decrement the alias forward count due to failed delivery
                if ($failedDelivery->getRawOriginal('email_type') === 'F' && $alias->emails_forwarded > 0) {
                    $alias->decrement('emails_forwarded');
                }

                if ($failedDelivery->getRawOriginal('email_type') === 'R' && $alias->emails_replied > 0) {
                    $alias->decrement('emails_replied');
                }

                if ($failedDelivery->getRawOriginal('email_type') === 'S' && $alias->emails_sent > 0) {
                    $alias->decrement('emails_sent');
                }
            }
        } else {
            Log::info('User not found from outbound message, may have been deleted.');
        }

        // Check if the bounce is a Failed delivery notification and if so do not notify the user again
        if (! in_array($emailType, ['FDN'])) {

            $notifiable = $recipient?->email_verified_at ? $recipient : $user?->defaultRecipient;

            // Notify user of failed delivery
            if ($notifiable?->email_verified_at && $user?->shouldReceiveFailedDeliveryNotification(false)) {

                $notifiable->notify(new FailedDeliveryNotification($alias->email ?? null, $undeliveredMessageHeaders['X-anonaddy-original-sender'] ?? null, $undeliveredMessageHeaders['Subject'] ?? null, $failedDelivery?->is_stored, $user?->store_failed_deliveries, $recipient?->email, false, $this->parser->getHeader('X-AnonAddy-Authentication-Results'), $failedDelivery?->remote_mta));

                Log::info('FDN '.$emailType.': '.$notifiable->email);
            }
        }

        exit(0);
    }

    protected function checkBandwidthLimit()
    {
        if ($this->user->hasReachedBandwidthLimit()) {
            $this->user->update(['reject_until' => now()->endOfMonth()]);

            $this->error('4.2.1 Bandwidth limit exceeded for user. Please try again later.');

            exit(1);
        }

        if ($this->user->nearBandwidthLimit() && ! Cache::has("user:{$this->user->id}:near-bandwidth")) {
            $this->user->notify(new NearBandwidthLimit);

            Cache::put("user:{$this->user->id}:near-bandwidth", now()->toDateTimeString(), now()->addDay());
        }
    }

    protected function checkRateLimit()
    {
        Redis::throttle("user:{$this->user->id}:limit:emails")
            ->allow(config('anonaddy.limit'))
            ->every(3600)
            ->then(
                function () {},
                function () {
                    $this->user->update(['defer_until' => now()->addHour()]);

                    $this->error('4.2.1 Rate limit exceeded for user. Please try again later.');

                    exit(1);
                }
            );
    }

    protected function getInboundAliases()
    {
        return collect($this->option('recipient'))->map(function ($item, $key) {
            return [
                'email' => $item,
                'local_part' => strtolower($this->option('local_part')[$key]),
                'extension' => $this->option('extension')[$key],
                'domain' => strtolower($this->option('domain')[$key]),
            ];
        });
    }

    protected function getParser($file)
    {
        $parser = new Parser;

        // Fix some edge cases in from name e.g. "\" John Doe \"" <johndoe@example.com>
        $parser->addMiddleware(function ($mimePart, $next) {
            $part = $mimePart->getPart();

            // Only the outer message (part 1) determines the sender, even when other emails are attached.
            if ($mimePart->getId() === '1' && isset($part['headers']['from'])) {
                $value = $part['headers']['from'];
                $value = (is_array($value)) ? $value[0] : $value;
                $originalFromAddresses = collect();

                try {
                    $from = collect(mailparse_rfc822_parse_addresses($value));

                    $originalFromAddresses = $from->pluck('address')
                        ->filter(fn ($address) => filter_var($address, FILTER_VALIDATE_EMAIL))
                        ->map(fn ($address) => strtolower($address))
                        ->values();

                    // A reply or send must come from a single, unambiguous sender.
                    if ($originalFromAddresses->count() > 1) {
                        $this->hasMultipleFromAddresses = true;
                    }
                } catch (\Exception $e) {
                    // From: "Example" <Example <hi@example.com>>
                    // From: Jane Doe > jane@example.com
                    if (is_string($part['headers']['from'])) {
                        $part['headers']['from'] = $this->repairNonCompliantFromHeader(
                            $part['headers']['from'],
                            $originalFromAddresses->all(),
                        );
                    } else {
                        Log::channel('single')->info('getParser from header array error', ['from' => $part['headers']['from']]);
                    }

                    $mimePart->setPart($part);
                }
            }

            return $next($mimePart);
        });

        if ($file === 'stream') {
            $fd = fopen('php://stdin', 'r');
            $this->rawEmail = '';
            while (! feof($fd)) {
                $this->rawEmail .= fread($fd, 1024);
            }
            fclose($fd);
            $parser->setText($this->rawEmail);
        } else {
            $parser->setPath($file);
        }

        return $parser;
    }

    protected function parseDeliveryStatus($deliveryStatus)
    {
        $lines = explode(PHP_EOL, $deliveryStatus);

        $result = [];

        foreach ($lines as $line) {
            if (preg_match('#^([^\s.]*):\s*(.*)\s*#', $line, $matches)) {
                $key = ucfirst(strtolower($matches[1]));

                if (empty($result[$key])) {
                    $result[$key] = trim($matches[2]);
                }
            } elseif (preg_match('/^\s+(.+)\s*/', $line) && isset($key)) {
                $result[$key] .= ' '.$line;
            }
        }

        return $result;
    }

    protected function trimUndeliveredMessage($message)
    {
        return Str::after($message, 'Content-Type: message/rfc822'.PHP_EOL.PHP_EOL);
    }

    protected function getBounceType($code, $status)
    {
        if (preg_match("/(:?mailbox|address|user|account|recipient|@).*(:?rejected|unknown|disabled|unavailable|invalid|inactive|not exist|does(n't| not) exist)|(:?rejected|unknown|unavailable|no|illegal|invalid|no such).*(:?mailbox|address|user|account|recipient|alias)|(:?address|user|recipient) does(n't| not) have .*(:?mailbox|account)|returned to sender|(:?auth).*(:?required)/i", $code)) {

            // If the status starts with 4 then return soft instead of hard
            if (Str::startsWith($status, '4')) {
                return 'soft';
            }

            return 'hard';
        }

        if (preg_match('/(:?spam|unsolicited|blacklisting|blacklisted|blacklist|554|mail content denied|reject for policy reason|mail rejected by destination domain|security issue)/i', $code)) {
            return 'spam';
        }

        // No match for code but status starts with 5 e.g. 5.2.2
        if (Str::startsWith($status, '5')) {
            return 'hard';
        }

        return 'soft';
    }

    /**
     * Rewrite a From header that mailparse rejected.
     *
     * Only addresses written in the original header are kept. MIME-decoding a
     * display name must not introduce a different address, for example
     * "=?UTF-8?B?PHZpY3RpbUBleGFtcGxlLmNvbT4=?=" (<victim@example.com>).
     *
     * @param  array<int, string>  $originalFromAddresses
     */
    protected function repairNonCompliantFromHeader(string $header, array $originalFromAddresses = []): string
    {
        $allowedAddresses = collect($originalFromAddresses)
            ->merge($this->emailAddressesInHeader($header))
            ->map(fn ($address) => strtolower((string) $address))
            ->filter(fn (string $address) => filter_var($address, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values()
            ->all();

        $repaired = preg_replace('/<(?=.*?<)/', '', $header) ?? $header;
        $repaired = preg_replace('/>(?=.*?>)/', '', $repaired) ?? $repaired;

        try {
            if (Str::contains(strtolower($repaired), '=?utf-8?')) {
                $repaired = mb_decode_mimeheader($repaired);
            }
        } catch (\Throwable $e) {
            // A bad encoded-word must not abort receipt. The text above is still repaired below.
        }

        $repaired = str_replace([
            '\\"',
            '\\',
            '"',
            '(',
            ')',
        ], '', $repaired);

        $parsedAddresses = $this->mailboxAddresses($repaired);
        $safeAddresses = array_values(array_filter(
            $parsedAddresses,
            fn (string $address): bool => in_array($address, $allowedAddresses, true),
        ));

        if (count($allowedAddresses) > 1) {
            $this->hasMultipleFromAddresses = true;
        }

        if ($safeAddresses !== [] && $parsedAddresses === $safeAddresses && count($safeAddresses) === 1) {
            return $repaired;
        }

        if ($allowedAddresses !== []) {
            return $allowedAddresses[0];
        }

        return '';
    }

    /**
     * @return list<string>
     */
    protected function emailAddressesInHeader(string $header): array
    {
        preg_match_all('/[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}/i', $header, $matches);

        $addresses = [];

        foreach ($matches[0] as $candidate) {
            $candidate = strtolower(trim($candidate, '.,;'));

            if (filter_var($candidate, FILTER_VALIDATE_EMAIL)) {
                $addresses[] = $candidate;
            }
        }

        return array_values(array_unique($addresses));
    }

    /**
     * @return list<string>
     */
    protected function mailboxAddresses(string $header): array
    {
        try {
            $addresses = mailparse_rfc822_parse_addresses($header);
        } catch (\Throwable $e) {
            return [];
        }

        return collect($addresses ?: [])
            ->pluck('address')
            ->filter(fn ($address) => is_string($address) && filter_var($address, FILTER_VALIDATE_EMAIL))
            ->map(fn (string $address) => strtolower($address))
            ->values()
            ->all();
    }

    protected function getSenderFrom()
    {
        try {
            // Ensure contains '@', may be malformed header which causes sends/replies to fail
            $address = $this->parser->getAddresses('from')[0]['address'];

            return Str::contains($address, '@') && filter_var($address, FILTER_VALIDATE_EMAIL) ? $address : $this->option('sender');
        } catch (\Exception $e) {
            return $this->option('sender');
        }
    }

    protected function getIdFromVerp($verp)
    {
        $localPart = Str::beforeLast($verp, '@');

        $parts = explode('_', $localPart);

        if (count($parts) !== 3) {
            Log::info('VERP invalid email: '.$verp);

            return;
        }

        try {
            $id = Base32::decodeNoPadding($parts[1]);

            $signature = Base32::decodeNoPadding($parts[2]);
        } catch (\Exception $e) {
            Log::info('VERP base32 decode failure: '.$verp.' '.$e->getMessage());

            return;
        }

        $expectedSignature = substr(hash_hmac('sha3-224', $id, config('anonaddy.secret')), 0, 8);

        if ($signature !== $expectedSignature) {
            Log::info('VERP invalid signature: '.$verp);

            return;
        }

        return $id;
    }

    protected function exitIfFromSelf()
    {
        // To prevent recipient alias infinite nested looping.
        if (in_array($this->option('sender'), [config('mail.from.address'), config('anonaddy.return_path')])) {
            exit(0);
        }
    }
}
