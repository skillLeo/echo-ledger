<?php

declare(strict_types=1);

namespace App\Services\Health;

use App\Enums\SttProviderKey;
use App\Exceptions\MissingPhpExtension;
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
use App\Services\Usage\AiRest;
use App\Stt\Exceptions\ProviderRefused;
use Illuminate\Database\LostConnectionDetector;
use Illuminate\Http\Client\RequestException;
use Illuminate\Mail\SendQueuedMailable;
use Illuminate\Notifications\SendQueuedNotifications;
use PDOException;
use Symfony\Component\Mailer\Exception\TransportExceptionInterface;
use Throwable;

/**
 * The kinds of problems an alarm mail can be about, each with its three sentences (TABLE): what is broken, what the
 * customer sees, what we do. The owner reads them, who is no programmer: short, simple English, and true also when we know
 * little. Never a person's name, a word of a call, an address or a key; {company}, {percent} and the like are filled in by
 * whoever raises the alarm, with a name from company() or a count. What is not in the table is Unknown, which says so.
 */
enum AlarmKind: string
{
    case Unknown = 'unknown';
    case Database = 'database';
    case DiskFull = 'disk_full';
    case DiskFilling = 'disk_filling';
    case Php = 'php';
    case Backup = 'backup';
    case Deletions = 'deletions';
    case LowCredit = 'low_credit';
    case NoCredit = 'no_credit';
    case SpendLimit = 'spend_limit';
    case BadKey = 'bad_key';
    case NoRoom = 'no_room';
    case RelayDown = 'relay_down';
    case NotReady = 'not_ready';
    case Recording = 'recording';
    case Transcript = 'transcript';
    case Extra = 'extra';
    case File = 'file';
    case Payment = 'payment';
    case Mail = 'mail';
    case ManyStarts = 'many_starts';
    case PageChanged = 'page_changed';
    case CallsLost = 'calls_lost';
    case CallsUnmarked = 'calls_unmarked';

    /** kind => [the subject after "Problem 4F2A:", what is broken, what the customer sees, what we do] */
    private const TABLE = [
        'unknown' => ['one part of the server does not work',
            'One part of the server does not work. We do not know yet which part it is.',
            'Maybe somebody saw an error message, or one thing did not work. We do not know yet how many people.',
            'We look for the cause in the log of the server and repair it.'],
        'database' => ['the server cannot reach its database',
            'The server cannot reach its database.',
            'The website and the apps cannot open accounts, recordings or texts. New recordings stay on the person\'s device and are sent later.',
            'We bring the database back and look whether anything is missing.'],
        'disk_full' => ['the disk of the server is full',
            'The disk of the server is full.',
            'New recordings cannot be saved on the server. They stay on the person\'s device and are sent later.',
            'We make room on the disk. If a bigger disk costs money, we ask you first.'],
        'disk_filling' => ['the disk of the server is {percent}% full',
            'The disk of the server is {percent}% full.',
            'Nothing yet. When the disk is full, no new recording can be saved on the server.',
            'We make room on the disk. If a bigger disk costs money, we ask you first.'],
        'php' => ['the server cannot save recordings safely',
            'The server lacks a part that it needs to save recordings safely.',
            'Uploads can fail now. Recordings stay on the person\'s device and are sent again later.',
            'We turn the missing part on again.'],
        'backup' => ['the backup did not finish',
            'The backup did not finish.',
            'Nothing. But if the server broke today, the newest data would be missing in the backup.',
            'We look for the cause and start the backup again.'],
        'deletions' => ['the list of deleted things is not complete',
            'The list of deleted things does not reach the backup.',
            'Nothing. But if we had to go back to the backup, something they deleted could come back.',
            'We look for the cause and complete the list.'],
        'low_credit' => ['the money at {company} is getting low',
            'The money at {company} is getting low: about {left} is left.',
            'Nothing yet. When it is used up, this can stand still: {does}. Recordings are safe.',
            'Please add money at {company} and write the new balance down in Admin, Server usage, Money left. Only you can pay.{old}'],
        'no_credit' => ['{company} has no credit from us any more',
            '{company} takes nothing more from us: the credit is used up.',
            'This can stand still now: {does}. Recordings are safe.',
            'Please add credit at {company}, or raise the monthly budget there if that is reached. Only you can pay. Then it works again by itself.'],
        'spend_limit' => ['the spending limit at {company} is reached',
            '{company} takes nothing more from us: the spending limit is reached.',
            'This can stand still now: {does}. Recordings are safe.',
            'Please raise the limit at {company}, or wait until it starts again. Only you can decide about money.'],
        'bad_key' => ['{company} does not accept our key',
            '{company} does not accept our key.',
            'This can stand still now: {does}. Recordings are safe.',
            'We check the key. If a new key is needed, we ask you for it.'],
        'no_room' => ['{company} has no room for more from us',
            '{company} has no room for more from us at this moment. Our account there is at its limit.',
            'This starts later, or another company does it: {does}. Recordings are safe.',
            'We look how often it happens and ask {company} for more room. If that costs money, we ask you first.'],
        'relay_down' => ['the server in Malaysia does not answer',
            'The server in Malaysia does not answer. The Call Assistant runs on it.',
            'The Call Assistant gives no help in calls. Recording goes on, and the text comes after the call as always.',
            'We start it again and look for the cause.'],
        'not_ready' => ['the server\'s own check found something',
            'The server\'s own check found something that is not ready.',
            'Some functions may be missing or slow, for example the Call Assistant.',
            'We look at the list of the check and repair what is missing.'],
        'recording' => ['a recording could not be put together',
            'A recording that reached the server could not be put together.',
            'This recording is not finished yet.',
            'We look for the cause and finish the recording from its parts, if they are all there.'],
        'transcript' => ['a recording could not be turned into text',
            'A recording could not be turned into text.',
            'The recording is safe. Its text is missing or comes later.',
            'We look for the cause and start it again.'],
        'extra' => ['an extra for a call was not made',
            'An extra for a call was not made, for example a title, notes or a report.',
            'This extra is missing. The recording and its text are not touched by this.',
            'We look for the cause and make it again.'],
        'file' => ['a file that somebody asked for was not made',
            'A file that somebody asked for was not made, for example a copy of their data.',
            'Somebody waits for a file that does not come.',
            'We look for the cause and make it again.'],
        'payment' => ['a message about a payment was not worked through',
            'A message from the payment company was not worked through.',
            'Somebody who paid may not have the right plan yet.',
            'We look at the payment and put the plan right.'],
        'mail' => ['an e-mail could not be sent',
            'The server could not send an e-mail.',
            'Somebody may wait for an e-mail, for example to confirm their address.',
            'We look for the cause and send it again where that is possible.'],
        'many_starts' => ['one account starts very many live sessions',
            'One account starts very many live sessions in one hour.',
            'Other customers see nothing. This account has to wait when it reaches its limit.',
            'We look whether it is a mistake in the app or somebody misuses it.'],
        'page_changed' => ['a saved page after a call was changed',
            'A saved page after a call was changed, and not by our app.',
            'Somebody could read or answer a page that is not the one that was saved.',
            'We look who changed it and put the right page back.'],
        'calls_lost' => ['calls in {language} lose translations',
            'In calls in {language}, {lost} of {sent} lines got no translation.',
            'For these lines people see the words of the call, but no translation.',
            'We look for the cause. Nothing was switched off.'],
        'calls_unmarked' => ['wrong facts without a mark in calls in {language}',
            'In calls in {language}, {wrong} of {checked} clear facts were wrong and had no mark.',
            'Somebody may have trusted a wrong number, name or date in a call.',
            'We look for the cause. Nothing was switched off.'],
    ];

    /** Which job is about what. A test holds the list to app/Jobs, so a new job has to say it here. */
    private const JOBS = [
        AssembleRecordingJob::class => self::Recording,
        FileRequestSubmissionJob::class => self::Recording,
        HoldRequestUploadJob::class => self::Recording,
        TranscribeFinalJob::class => self::Transcript,
        EngineFallbackJob::class => self::Transcript,
        ProcessSttWebhookJob::class => self::Transcript,
        MakeAccountExportJob::class => self::File,
        MakeAiExportJob::class => self::File,
        MakeAgreedPaperJob::class => self::File,
        ProcessFreemiusWebhookJob::class => self::Payment,
        SendQueuedMailable::class => self::Mail,
        SendQueuedNotifications::class => self::Mail,
        BuildAssistPrepJob::class => self::Extra,
        CompareAfterCallJob::class => self::Extra,
        DescribeScreenJob::class => self::Extra,
        DoubleCheckJob::class => self::Extra,
        ExtractClientFileJob::class => self::Extra,
        MakeAssistReportJob::class => self::Extra,
        MakeAutoTitleJob::class => self::Extra,
        MakeCallNotesJob::class => self::Extra,
        MakeNameFormsJob::class => self::Extra,
        MakePageDraftJob::class => self::Extra,
        MakeSuggestedFixesJob::class => self::Extra,
        MakeTranscriptViewsJob::class => self::Extra,
        ReadAssistPrepItemJob::class => self::Extra,
        ReadForFactsJob::class => self::Extra,
        RefreshClientBriefJob::class => self::Extra,
        ScoreAccuracyJob::class => self::Extra,
        ShortNoteCheckJob::class => self::Extra,
        UpdateLiveFactsJob::class => self::Extra,
        UpdateLiveSummaryJob::class => self::Extra,
        WriteSentencesJob::class => self::Extra,
    ];

    /** What a company does for the customers, by its name; without one, turning recordings into text. */
    private const COMPANIES = [
        'anthropic' => ['Anthropic', 'titles, notes, reports and answers of the AI'],
        'assemblyai' => ['AssemblyAI', 'live captions, dictation and the text of some recordings'],
        'soniox' => ['Soniox', 'live captions, live translation and the text of some recordings'],
        'elevenlabs' => ['ElevenLabs', self::TEXTS],
        'groq' => ['Groq', self::TEXTS],
        'gemini' => ['Gemini', self::TEXTS],
        'azure_mai' => ['Microsoft Azure', self::TEXTS],
    ];

    private const TEXTS = 'the text of some recordings';

    /** A part of a company's address => its key in COMPANIES. */
    private const HOSTS = ['anthropic.com' => 'anthropic', 'assemblyai.com' => 'assemblyai', 'soniox.com' => 'soniox', 'elevenlabs.io' => 'elevenlabs',
        'groq.com' => 'groq', 'googleapis.com' => 'gemini', 'azure.com' => 'azure_mai', 'microsoft.com' => 'azure_mai'];

    /** MariaDB's numbers for "not now": no room for a connection, no way in, no answer. A mistake in a question is none. */
    private const DATABASE_AWAY = '/SQLSTATE\[\w+\]:?[^\[]*\[(?:1040|1044|1045|1049|1203|1226|2002|2003|2005|2006|2013)\]/';

    /**
     * The sentences of this kind with [$with] filled in.
     *
     * @param  array<string, scalar>  $with
     * @return array{subject: string, broken: string, customer: string, we: string}
     */
    public function words(array $with = []): array
    {
        $fill = [];
        foreach ($with as $name => $value) {
            $fill['{'.$name.'}'] = (string) $value;
        }

        return array_combine(['subject', 'broken', 'customer', 'we'], array_map(static fn (string $text): string => strtr($text, $fill), self::TABLE[$this->value]));
    }

    /** A problem of the server that every super admin hears of, as before; the others go to the alarms' own address only. */
    public function forAdmins(): bool
    {
        return in_array($this, [self::DiskFilling, self::Php, self::LowCredit, self::NoCredit, self::SpendLimit, self::BadKey, self::RelayDown, self::CallsLost, self::CallsUnmarked], true);
    }

    /** @param  string  $job  the job's class */
    public static function ofJob(string $job): self
    {
        return self::JOBS[$job] ?? self::Unknown;
    }

    /**
     * The name of the company [$key] (an engine's key, or `anthropic`) and what it does, for the sentences.
     *
     * @return array{company: string, does: string}
     */
    public static function company(string $key): array
    {
        [$name, $does] = self::COMPANIES[$key] ?? [SttProviderKey::tryFrom($key)?->getLabel() ?? 'A company we use', self::TEXTS];

        return ['company' => $name, 'does' => $does];
    }

    /** What a company's answer with [$status] means for our account, or null when it is about something else. */
    public static function ofStatus(int $status): ?self
    {
        return match ($status) {
            402 => self::NoCredit,
            401, 403 => self::BadKey,
            429 => self::NoRoom,
            default => null,
        };
    }

    /**
     * What [$e] is about when it is known well enough for one problem of its own, however many places meet it: the problem's
     * key, its kind, and what its sentences need. Null for any other error.
     *
     * @return array{0: string, 1: self, 2: array<string, string>}|null
     */
    public static function ofError(Throwable $e): ?array
    {
        for ($at = $e; $at !== null; $at = $at->getPrevious()) {
            if (preg_match('/No space left on device|Disk quota exceeded|database or disk is full/i', $at->getMessage()) === 1) {
                return ['disk-full', self::DiskFull, []];
            }
            if ($at instanceof PDOException && (preg_match(self::DATABASE_AWAY, $at->getMessage()) === 1 || (new LostConnectionDetector)->causedByLostConnection($at))) {
                return ['database', self::Database, []];
            }
            if ($at instanceof MissingPhpExtension) {
                return [ServerHealth::PROBLEM, self::Php, []];
            }
            if ($at instanceof TransportExceptionInterface) {
                return ['mail', self::Mail, []];
            }
            if ($at instanceof ProviderRefused) {
                // It has read the answer: AssemblyAI says "no credit" with more than one status. Over with stt:refusal-alert.
                $company = SttProviderKey::AssemblyAi->value;
                $kind = ['no_credit' => self::NoCredit, 'bad_key' => self::BadKey, 'too_many' => self::NoRoom][$at->kind] ?? null;

                return $kind === null ? null : [Alarms::companyKey($company, $kind), $kind, self::company($company)];
            }
            if (($kind = AiRest::problem($at)) !== null) {
                return [Alarms::companyKey('anthropic', $kind), $kind, self::company('anthropic')];
            }
            if ($at instanceof RequestException && ($kind = self::ofStatus($at->response->status())) !== null) {
                $host = strtolower((string) $at->response->effectiveUri()?->getHost());
                foreach (self::HOSTS as $part => $company) {
                    if ($host === $part || str_ends_with($host, '.'.$part)) {
                        return [Alarms::companyKey($company, $kind), $kind, self::company($company)];
                    }
                }
            }
        }

        return null;
    }
}
