<?php

declare(strict_types=1);

namespace App\Services\Accounts;

use App\Jobs\AssembleRecordingJob;
use App\Jobs\BuildAssistPrepJob;
use App\Jobs\CompareAfterCallJob;
use App\Jobs\DescribeScreenJob;
use App\Jobs\DoubleCheckJob;
use App\Jobs\EngineFallbackJob;
use App\Jobs\ExtractClientFileJob;
use App\Jobs\FileRequestSubmissionJob;
use App\Jobs\HoldRequestUploadJob;
use App\Jobs\MakeAccountExportJob;
use App\Jobs\MakeAgreedPaperJob;
use App\Jobs\MakeAiExportJob;
use App\Jobs\MakeAssistReportJob;
use App\Jobs\MakeAutoTitleJob;
use App\Jobs\MakeCallNotesJob;
use App\Jobs\MakeNameFormsJob;
use App\Jobs\MakePageDraftJob;
use App\Jobs\MakeSuggestedFixesJob;
use App\Jobs\MakeTranscriptViewsJob;
use App\Jobs\ProcessFreemiusWebhookJob;
use App\Jobs\ProcessSttWebhookJob;
use App\Jobs\ReadAssistPrepItemJob;
use App\Jobs\ReadForFactsJob;
use App\Jobs\RefreshClientBriefJob;
use App\Jobs\ScoreAccuracyJob;
use App\Jobs\ShortNoteCheckJob;
use App\Jobs\TranscribeFinalJob;
use App\Jobs\UpdateLiveFactsJob;
use App\Jobs\UpdateLiveSummaryJob;
use App\Jobs\WriteSentencesJob;
use App\Mail\AgreementAnsweredMail;
use App\Mail\CostAlertMail;
use App\Mail\DeletionCancelledMail;
use App\Mail\DeletionScheduledMail;
use App\Mail\EmailChangedMail;
use App\Mail\EmailCodeMail;
use App\Mail\EmailRestoreNoticeMail;
use App\Mail\ExportReadyMail;
use App\Mail\InvitationMail;
use App\Mail\LoginAlertMail;
use App\Mail\MailServerChangedMail;
use App\Mail\PageAfterCallMail;
use App\Mail\PlanChangeCancelledMail;
use App\Mail\PlanChangeMovedMail;
use App\Mail\PlanChangeRefundMail;
use App\Mail\RequestReceivedMail;
use App\Mail\ResetPasswordMail;
use App\Mail\RetentionWarningMail;
use App\Mail\SecurityChangeMail;
use App\Mail\ShareReceivedMail;
use App\Mail\SignCodeMail;
use App\Mail\SpendAlertMail;
use App\Mail\StaffNoticeMail;
use App\Mail\StorageAddonMail;
use App\Mail\StorageAlertMail;
use App\Mail\StudentEmailMail;
use App\Mail\SupportMessageMail;
use App\Mail\TranscriptFailedMail;
use App\Mail\TranscriptReadyMail;
use App\Mail\TrialEndedMail;
use App\Mail\UnusualUsageMail;
use App\Mail\UpgradeDecidedMail;
use App\Mail\UpgradeReceiptRequestedMail;
use App\Mail\UpgradeRequestAlertMail;
use App\Mail\VerifyEmailMail;
use App\Mail\WelcomeMail;
use App\Models\User;
use App\Support\EmailAddress;
use App\Support\WebAddresses;
use Illuminate\Notifications\SendQueuedNotifications;
use Illuminate\Queue\CallQueuedClosure;
use Illuminate\Support\Facades\Crypt;

/**
 * Whose a job in the queue is, for when that account is erased (ErasedPeople): it goes along, and every other one is somebody
 * else's work and stays. FIELDS says it for every class that can wait there, by the fields that name an account: the address a
 * mail goes to, the address or the number of who sent it, or whom it is about or works for. What its words say never counts:
 * a message to support, a note, a page to one's customer may name anybody.
 *
 * A job is read as it is stored, without making it: nothing of it runs.
 */
final class WhoseJob
{
    /** @var array<class-string, list<string>> */
    public const array FIELDS = [
        // Our mails to the holder of an account, staff too. "Customer #12" in an alert is a number that leads to nobody later.
        AgreementAnsweredMail::class => ['to'],
        CostAlertMail::class => ['to'],
        DeletionCancelledMail::class => ['to'],
        DeletionScheduledMail::class => ['to'],
        EmailChangedMail::class => ['to'],
        EmailRestoreNoticeMail::class => ['to'],
        ExportReadyMail::class => ['to'],
        LoginAlertMail::class => ['to'],
        MailServerChangedMail::class => ['to'],
        PlanChangeCancelledMail::class => ['to'],
        PlanChangeMovedMail::class => ['to'],
        RequestReceivedMail::class => ['to'],
        ResetPasswordMail::class => ['to'],
        RetentionWarningMail::class => ['to'],
        SecurityChangeMail::class => ['to'],
        SpendAlertMail::class => ['to'],
        StorageAddonMail::class => ['to'],
        StorageAlertMail::class => ['to'],
        TranscriptFailedMail::class => ['to'],
        TranscriptReadyMail::class => ['to'],
        TrialEndedMail::class => ['to'],
        UpgradeDecidedMail::class => ['to'],
        UpgradeReceiptRequestedMail::class => ['to'],
        VerifyEmailMail::class => ['to'],
        WelcomeMail::class => ['to'],
        // To a new address of theirs, which the account does not have yet.
        EmailCodeMail::class => ['to', 'accountId'],
        // To an address typed for the student offer (TYPED).
        StudentEmailMail::class => ['to'],
        // From one account to another: both, as its link leads nowhere without either.
        InvitationMail::class => ['to', 'accountId'],
        ShareReceivedMail::class => ['to', 'senderEmail'],
        // In somebody's name to their customer, or to us: theirs alone.
        PageAfterCallMail::class => ['ownerEmail'],
        SupportMessageMail::class => ['fromEmail'],
        // To staff, about a customer. The notice that an account goes with a payment in it names nobody, and has no number:
        // it must still reach them (PaymentProofs).
        PlanChangeRefundMail::class => ['to', 'email'],
        StaffNoticeMail::class => ['to', 'accountId'],
        UnusualUsageMail::class => ['to', 'email'],
        UpgradeRequestAlertMail::class => ['to', 'email'],
        // Work for an account.
        BuildAssistPrepJob::class => ['accountId'],
        MakeAgreedPaperJob::class => ['userId'],
        ReadForFactsJob::class => ['userId'],
        // Every notification, of Laravel's or Filament's too, is whose it goes to.
        SendQueuedNotifications::class => ['notifiables'],
        // They carry the id of a recording, a file, an export …, and nothing that was said: without that thing they do nothing.
        AssembleRecordingJob::class => [],
        CallQueuedClosure::class => [],
        CompareAfterCallJob::class => [],
        DescribeScreenJob::class => [],
        DoubleCheckJob::class => [],
        EngineFallbackJob::class => [],
        ExtractClientFileJob::class => [],
        FileRequestSubmissionJob::class => [],
        HoldRequestUploadJob::class => [],
        MakeAccountExportJob::class => [],
        MakeAiExportJob::class => [],
        MakeAssistReportJob::class => [],
        MakeAutoTitleJob::class => [],
        MakeCallNotesJob::class => [],
        MakeNameFormsJob::class => [],
        MakePageDraftJob::class => [],
        MakeSuggestedFixesJob::class => [],
        MakeTranscriptViewsJob::class => [],
        ProcessFreemiusWebhookJob::class => [],
        ProcessSttWebhookJob::class => [],
        ReadAssistPrepItemJob::class => [],
        RefreshClientBriefJob::class => [],
        ScoreAccuracyJob::class => [],
        ShortNoteCheckJob::class => [],
        TranscribeFinalJob::class => [],
        UpdateLiveFactsJob::class => [],
        UpdateLiveSummaryJob::class => [],
        WriteSentencesJob::class => [],
        // Sent at once, so it never waits: the code for somebody who signs.
        SignCodeMail::class => [],
    ];

    /** The mail, the notification or the job that the stored [$payload] is of; '' when it does not say. */
    public static function classOf(string $payload): string
    {
        return self::named(json_decode($payload, true), 'displayName');
    }

    /**
     * Whether the stored [$payload] is of the account [$id], known by one of [$addresses]. [$typed] are those for its student
     * offer, which may be somebody else's: only the mail that asks for one of them counts there.
     *
     * @param  list<string>  $addresses
     * @param  list<string>  $typed
     */
    public static function is(string $payload, int $id, array $addresses, array $typed = []): bool
    {
        $job = json_decode($payload, true);
        if (($fields = self::fields($job)) === []) {
            return false;
        }
        $class = self::named($job, 'displayName');
        $of = $class === StudentEmailMail::class ? $typed : $addresses;
        $stored = self::stored($job);
        foreach (self::values($stored, $fields) as $value) {
            if (is_int($value) ? $value === $id : array_any($of, fn (string $email): bool => User::sameAddress($value, $email))) {
                return true;
            }
        }
        if ($class !== StaffNoticeMail::class || array_key_exists('accountId', $stored)) {
            return false;
        }

        // Queued before it had that number (2.4.0): our own words, which say whom it is about with the whole address.
        $words = WebAddresses::asTyped(($stored['title'] ?? '').' '.($stored['body'] ?? ''));

        return array_any($of, fn (string $email): bool => preg_match(EmailAddress::whole($email), $words) === 1);
    }

    /** @return list<string> the addresses that the mail stored in [$payload] goes to */
    public static function goesTo(string $payload): array
    {
        return array_values(array_filter(self::values(self::stored(json_decode($payload, true)), ['to']), is_string(...)));
    }

    /** @return list<string> the FIELDS of the class of [$job], by its own name or by that of what carries it (a notification) */
    private static function fields(mixed $job): array
    {
        return self::FIELDS[self::named($job, 'displayName')] ?? self::FIELDS[self::named($job['data'] ?? null, 'commandName')] ?? [];
    }

    /** The name [$key] of [$job], which may be anything that somebody put into the table. */
    private static function named(mixed $job, string $key): string
    {
        $name = is_array($job) ? ($job[$key] ?? null) : null;

        return is_string($name) ? $name : '';
    }

    /**
     * The addresses and account numbers in [$fields] of a stored mail or job.
     *
     * @param  array<string, mixed>  $stored
     * @param  list<string>  $fields
     * @return list<string|int>
     */
    private static function values(array $stored, array $fields): array
    {
        $values = [];
        foreach ($fields as $field) {
            $value = $stored[$field] ?? null;
            $values[] = match (true) {
                is_int($value), is_string($value) => [$value],
                is_array($value) => array_values(array_filter(array_column($value, 'address'), is_string(...))), // a mail's `to`
                is_object($value) => self::account((array) $value),
                default => [],
            };
        }

        return array_merge(...$values);
    }

    /**
     * The account a notification goes to, as the queue stores a model: its class and its number.
     *
     * @param  array<string, mixed>  $model
     * @return list<int>
     */
    private static function account(array $model): array
    {
        return ($model['class'] ?? null) === User::class ? array_map(intval(...), array_values((array) ($model['id'] ?? []))) : [];
    }

    /**
     * The fields of the mail, or else of the job, that is stored in [$job], read as its worker reads it (CallQueuedHandler) but
     * without making any of its objects. Empty when it cannot be opened.
     *
     * @return array<string, mixed>
     */
    private static function stored(mixed $job): array
    {
        $command = self::named(is_array($job) ? ($job['data'] ?? null) : null, 'command');
        $read = fn (mixed $text): mixed => is_string($text) ? @unserialize($text, ['allowed_classes' => false]) : null;
        if (! str_starts_with($command, 'O:')) {
            $command = $read(rescue(fn (): string => Crypt::decryptString($command), null, report: false));
        }
        $fields = (array) $read($command);

        return (array) ($fields['mailable'] ?? $fields);
    }
}
