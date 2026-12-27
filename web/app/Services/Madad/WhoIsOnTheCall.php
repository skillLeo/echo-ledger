<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Enums\SourceApp;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientContact;
use App\Services\Callers\CallerMatcher;
use App\Support\PhoneNumber;
use App\Support\UrduText;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use stdClass;

/**
 * Who may be on the call (docs/MADAD_API.md, MM-16b): at most two of the person's own files, each with the reason, for the
 * top of the list they pick from. A name on a screen is what a stranger typed, so this is only a question: it opens no
 * file, files no recording and tells nothing about a file but its name.
 *
 * A name counts when it is the same name, also typed with another keyboard's letters (علي, علی), with emoji or with what
 * a meeting puts behind it ("(Guest)"). One that only sounds or looks alike is another person.
 */
final readonly class WhoIsOnTheCall
{
    /** Two can be compared at a glance while the phone rings. */
    public const MOST = 2;

    /** Shorter names ("Al", "HR") stand in every second title. */
    private const LETTERS_IN_TITLE = 3;

    /** What meetings put behind a name, in the languages of our apps. */
    private const BEHIND_NAME = '/\s*[(\[](?:guest|host|co-?host|me|you|external|unverified|organi[sz]er|presenter|ضيف|المضيف|مضيف|مہمان|میزبان)(?:\s*[,،]\s*\p{L}+)*[)\]]\s*$/iu';

    /** What the windows and notifications of calls say when they name nobody, in the languages of our apps. */
    private const NOBODYS_WORDS = ['whatsapp', 'business', 'web', 'zoom', 'google', 'meet', 'microsoft', 'teams', 'telegram', 'signal', 'messenger', 'facebook', 'instagram',
        'skype', 'slack', 'huddle', 'discord', 'phone', 'call', 'calling', 'voice', 'video', 'audio', 'meeting', 'room', 'chat', 'new', 'incoming', 'outgoing', 'ongoing', 'ringing',
        'connecting', 'واتساب', 'زوم', 'تيمز', 'مكالمة', 'مكالمه', 'صوتية', 'هاتفية', 'فيديو', 'اجتماع', 'واردة', 'صادرة', 'جارية', 'واٹس', 'ایپ', 'میٹنگ', 'کال', 'فون', 'وائس', 'ویڈیو'];

    /** Beside them: a clock or a counter ("0:12", "(1)"), a sign, and the code of a Google meeting. */
    private const NO_WORD = '/^(?:\d{1,2}|[^\p{L}\p{N}]+|[a-z]{3}-[a-z]{4}-[a-z]{3})$/u';

    public function __construct(private int $workspaceId, private int $userId) {}

    /**
     * @param  SourceApp|null  $app  where the call runs
     * @return array{files: list<array{id: string, name: string, kind: string|null, why: string}>, more: bool}
     */
    public function find(?string $name, ?string $number, ?string $title, ?SourceApp $app = null): array
    {
        $calling = PhoneNumber::read($number);
        $keys = $calling?->keys() ?? [];
        $email = array_find(array_map(static fn (?string $text): string => mb_strtolower(trim((string) $text)), [$number, $name]), static fn (string $text): bool => filter_var($text, FILTER_VALIDATE_EMAIL) !== false);
        $said = $email === null || $email !== mb_strtolower(trim((string) $name)) ? self::name(CallerMatcher::cleanName($name)) : '';
        $words = self::name($title);
        if ($calling === null && $email === null && $said === '' && $words === '') {
            return $this->last($app);
        }

        $files = $this->files()->toBase()->get(['id', 'name', 'kind'])->keyBy('id');
        $why = []; // By file, the strongest reason first.
        $inTitle = [];
        $note = function (string $file, ?string $itsName, ?stdClass $contact = null) use (&$why, &$inTitle, $calling, $keys, $email, $said, $words): void {
            $known = self::name($itsName);
            $reason = match (true) {
                // Numbers of two countries can have the same key: +966 50 123 4567 and +971 50 123 4567 are two people.
                $calling !== null && in_array($contact?->phone_digits, $keys, true) && PhoneNumber::read($contact?->phone)?->same($calling) === true => 'number',
                $email !== null && mb_strtolower(trim((string) $contact?->email)) === $email => 'email',
                $said !== '' && $known === $said => 'name',
                default => null,
            };
            if ($reason !== null) {
                $why[$reason][$file] = true;
            } elseif (mb_strlen($known) >= self::LETTERS_IN_TITLE && str_contains(" {$words} ", " {$known} ")) {
                $inTitle[$known][$file] = true;
            }
        };
        foreach (ClientContact::query()->whereIn('client_id', $this->files()->select('id'))->toBase()->get(['client_id', 'name', 'phone', 'phone_digits', 'email']) as $contact) {
            $note($contact->client_id, $contact->name, $contact);
        }
        foreach ($files as $file) {
            $note($file->id, $file->name);
        }
        $why['title'] = self::longest($inTitle);

        return $this->answer($files, $why) ?? ($calling === null && $email === null && $said === '' && self::namesNobody($words) ? $this->last($app) : ['files' => [], 'more' => false]);
    }

    /** @return Builder<Client> the person's own files in this workspace: never a teammate's, also not one that is shared with them */
    private function files(): Builder
    {
        return Client::acrossPeople()->where('workspace_id', $this->workspaceId)->where('user_id', $this->userId);
    }

    /** @return Builder<CaptureSession> their own recordings here, none in Trash */
    private function calls(): Builder
    {
        return CaptureSession::query()->withoutGlobalScopes()->whereNull('deleted_at')->where('workspace_id', $this->workspaceId)->where('user_id', $this->userId);
    }

    /**
     * One form of a name for comparing: as the filing of recordings reads it, without a meeting's additions, in one kind of
     * Arabic letters. The letters come first, because a vowel sign would split a word in two; and only where there are such
     * letters, because thousands of names are read while the phone rings.
     */
    private static function name(?string $name): string
    {
        $name = (string) $name;
        if (strpbrk($name, '([') !== false) {
            $name = (string) preg_replace(self::BEHIND_NAME, '', $name);
        }

        return CallerMatcher::normalName(preg_match('/[\x{0600}-\x{06FF}]/u', $name) === 1 ? UrduText::fold($name) : $name);
    }

    /**
     * Whether a title is only what the app writes itself. Any other word can be the name of somebody who is new here: then
     * the one of last time would be a wrong guess at the top of the list.
     */
    private static function namesNobody(string $words): bool
    {
        $own = array_map(self::name(...), self::NOBODYS_WORDS);

        return array_all(explode(' ', $words), static fn (string $word): bool => $word === '' || in_array($word, $own, true) || preg_match(self::NO_WORD, $word) === 1);
    }

    /**
     * A title that holds "Ali Hassan" also holds "Ali": the short name inside a longer one that stands there is no reason
     * of its own.
     *
     * @param  array<string, array<string, true>>  $inTitle  files by the name that stands in the title
     * @return array<string, true>
     */
    private static function longest(array $inTitle): array
    {
        $names = array_map(strval(...), array_keys($inTitle));
        $files = [];
        foreach ($names as $name) {
            if (! array_any($names, static fn (string $other): bool => $other !== $name && str_contains(" {$other} ", " {$name} "))) {
                $files += $inTitle[$name];
            }
        }

        return $files;
    }

    /**
     * The number first, then the address, then the whole name, then a name in the title; among equal ones the file they
     * spoke to last, then the newest.
     *
     * @param  Collection<array-key, stdClass>  $files  by id
     * @param  array<string, array<string, true>>  $why
     * @return array{files: list<array{id: string, name: string, kind: string|null, why: string}>, more: bool}|null null when there is none
     */
    private function answer(Collection $files, array $why): ?array
    {
        $reasons = [];
        foreach (['number', 'email', 'name', 'title'] as $reason) {
            foreach (array_keys($why[$reason] ?? []) as $file) {
                $reasons[$file] ??= $reason;
            }
        }
        if ($reasons === []) {
            return null;
        }
        $rank = array_flip(['number', 'email', 'name', 'title']);
        $spoken = count($reasons) === 1 ? collect() : $this->calls()->whereIn('client_id', array_keys($reasons))->toBase()->groupBy('client_id')->selectRaw('client_id, max(started_at) as at')->pluck('at', 'client_id');
        uksort($reasons, static fn (string $a, string $b): int => [$rank[$reasons[$a]], (string) $spoken->get($b), $b] <=> [$rank[$reasons[$b]], (string) $spoken->get($a), $a]);

        return [
            'files' => array_map(static fn (string $file): array => self::entry($files[$file], $reasons[$file]), array_slice(array_keys($reasons), 0, self::MOST)),
            'more' => count($reasons) > self::MOST,
        ];
    }

    /**
     * The screen says nothing about who it is: the one they last spoke to in this app is the best guess there is.
     *
     * @return array{files: list<array{id: string, name: string, kind: string|null, why: string}>, more: bool}
     */
    private function last(?SourceApp $app): array
    {
        $file = $app === null ? null : $this->calls()->where('source_app', $app)->whereIn('client_id', $this->files()->select('id'))->latest('started_at')->toBase()->value('client_id');
        $row = $file === null ? null : $this->files()->whereKey($file)->toBase()->first(['id', 'name', 'kind']);

        return ['files' => $row === null ? [] : [self::entry($row, 'last')], 'more' => false];
    }

    /** @return array{id: string, name: string, kind: string|null, why: string} */
    private static function entry(stdClass $file, string $why): array
    {
        return ['id' => $file->id, 'name' => $file->name, 'kind' => $file->kind, 'why' => $why];
    }
}
