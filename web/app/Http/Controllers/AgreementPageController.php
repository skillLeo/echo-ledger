<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ClientAgreementAnswer;
use App\Models\ClientAgreementLink;
use App\Models\User;
use App\Services\Madad\Agreed\LockState;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageOnLink;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\AgreementOnPage;
use App\Services\Madad\PageLinks;
use App\Services\SettingsRepository;
use App\Support\ServerNames;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Session;
use Illuminate\Support\HtmlString;
use IntlTimeZone;

/**
 * The page a client opens from a link to say whether an agreement is right (docs/MADAD_API.md, MM-13a), behind Madad's
 * public door (MadadPublicPage). It needs no account, no script, no session and no cookie.
 *
 * Opening it saves nothing. A press on a button sends the fingerprint of the text that was shown and the opened page's
 * one-time code. Names, prices and topics stand only inside the page: not in its address, title, preview, headers or file
 * names, and no answer sends the reader on to another address.
 *
 * A page after a call (AG-02) stands at the same address with a shorter key: the lines are shown the same way, and what can be
 * pressed is more (PageLinks, Agreed\Page). It has a lock and one cookie, which only a POST sets.
 *
 * @phpstan-import-type Shown from AgreementOnPage
 */
final class AgreementPageController extends Controller
{
    /** What the client may write under "Something is different" (the door of a project takes no more). */
    public const LETTERS = 500;

    /** Of a text that was too long, this much comes back into the field to be made shorter. */
    private const LETTERS_BACK = 2_000;

    /** What came in one field of a page after a call: more is refused before anything reads it. */
    private const BYTES = 64 * 1024;

    /** The sentence for what the rules of a page refuse, and the answer's status. Whatever is not here: "not saved, press again". */
    private const REFUSED = [
        'old version' => ['changed', 409], 'too old' => ['late', 422], 'already agreed' => ['all_yes', 409], 'not on this page' => ['reader', 422], 'no name' => ['no_name', 422],
        'too much' => ['long', 422], 'too big' => ['too_big', 422], 'nothing changed' => ['same', 422], 'words and value differ' => ['differ', 422], 'unknown reason' => ['no_reason', 422],
    ];

    private const RIGHT_TO_LEFT = ['ar', 'fa', 'he', 'ur'];

    public function __construct(private readonly AgreementLinks $links, private readonly PageLinks $pages) {}

    public function show(Request $request, string $token): Response
    {
        if (PageLinks::isOne($token)) {
            ['link' => $link, 'page' => $page] = $this->pages->open($token) ?? abort(404);
            $says = $this->pages->lock($link, $request);

            return $says === LockState::Open ? $this->after($request, $token, $link, $page, $request->query('step') === 'no' ? 'no' : 'ask') : $this->locked($request, $token, $link, $page, $says);
        }
        ['link' => $link, 'page' => $page] = $this->links->open($token) ?? abort(404);
        $last = $this->links->lastAnswer($link, $page);
        $step = $request->query('step');

        return $this->page($request, $token, $link, $page, match (true) {
            $step === 'done' && $last !== null => 'done',
            $step === 'different' => 'different',
            default => 'ask',
        }, $last);
    }

    public function answer(Request $request, string $token): Response
    {
        if (PageLinks::isOne($token)) {
            return $this->press($request, $token);
        }
        ['link' => $link, 'page' => $page] = $this->links->open($token) ?? abort(404);
        $answer = $request->post('answer') === 'yes' ? 'yes' : 'different';
        $step = $answer === 'yes' ? 'ask' : 'different';
        $again = fn (string $note, int $status = 422): Response => $this->page($request, $token, $link, $page, $step, $this->links->lastAnswer($link, $page), $note, $status);
        [$fingerprint, $code, $words] = array_map(fn (string $name): string => is_string($request->post($name)) ? $request->post($name) : '', ['fingerprint', 'code', 'words']);

        // Another website sent it, not our page. (Older browsers do not say; they still need the page's code.)
        if (! in_array($request->headers->get('Sec-Fetch-Site', 'same-origin'), ['same-origin', 'none'], true)) {
            return $again('again');
        }
        if (self::signedInAs($request, $link->user_id)) {
            return $again('own');
        }
        $line = $answer === 'different' && is_string($request->post('line')) && ctype_digit($request->post('line')) ? (int) $request->post('line') : null;
        $line = $line !== null && $line < count(array_values($page->shown)[0]['points']) ? $line : null;
        // Far too long is refused by its size, before anything reads it (a letter has at most four bytes).
        if ($answer === 'different' && strlen($words) > 8 * self::LETTERS) {
            return $again('long');
        }
        $words = $answer === 'different' ? self::plain($words) : null;
        if ($words !== null && mb_strlen($words) > self::LETTERS) {
            return $again('long');
        }
        if ($answer === 'different' && $words === null && $line === null) {
            return $again('empty');
        }

        $result = $this->links->answer($link, $fingerprint, $code, $answer, $line, $words);
        if ($result === AgreementLinks::GONE) {
            abort(404);
        }
        if ($result !== AgreementLinks::SAVED && $result !== AgreementLinks::CHANGED) {
            return $result === AgreementLinks::TOO_MANY ? $again('many', 429) : $again('again');
        }
        // Read again: the answer that was saved, or the version that stands there now.
        ['link' => $link, 'page' => $page] = $this->links->open($token) ?? abort(404);
        $last = $this->links->lastAnswer($link, $page);

        return $result === AgreementLinks::SAVED && $last !== null
            ? $this->page($request, $token, $link, $page, 'done', $last)
            : $this->page($request, $token, $link, $page, 'ask', $last, 'changed', 409);
    }

    /** What the page shows, in all its languages, as a file to keep. */
    public function copy(Request $request, string $token): Response
    {
        if (PageLinks::isOne($token)) {
            ['link' => $link, 'page' => $page] = $this->pages->open($token) ?? abort(404);
            $says = $this->pages->lock($link, $request);

            return $says === LockState::Open ? $this->record($link, $page->shown, $page->page->version(), $page->page->fingerprint(), self::saidOn($page->page, (string) $link->person))
                : $this->locked($request, $token, $link, $page, $says);
        }
        ['link' => $link, 'page' => $page] = $this->links->open($token) ?? abort(404);
        $last = $this->links->lastAnswer($link, $page);

        return $this->record($link, $page->shown, $page->version, $page->fingerprint, $last === null ? null : [$last->answer === 'yes' ? 'was_yes' : 'was_different', $last->created_at]);
    }

    /**
     * @param  Shown  $all
     * @param  array{0: string, 1: CarbonInterface}|null  $last  the sentence about the last answer, and when it was given
     */
    private function record(ClientAgreementLink $link, array $all, int $version, string $fingerprint, ?array $last): Response
    {
        $parts = [];
        foreach ($all as $language => $shown) {
            $words = self::words((string) $language);
            $parts[(string) $language] = ['shown' => $shown, 't' => $words, 'dir' => self::direction((string) $language),
                'answered' => $last === null ? null : str_replace(':at', self::at($link, $last[1], $words), $words[$last[0]])];
        }

        return response()->view('agreement.copy', ['parts' => $parts, 'version' => $version, 'fingerprint' => $fingerprint, 'line' => self::line(...)])
            ->header('Content-Disposition', 'attachment; filename="agreement-record.html"');
    }

    // ---- A page after a call -------------------------------------------------------------------------------------------

    /**
     * One press on a page after a call: `digits` for the lock, `opened` when the page was really on a screen, and the answers `yes`,
     * `no`, `changes` and `back` (take my answer back).
     */
    private function press(Request $request, string $token): Response
    {
        ['link' => $link, 'page' => $page] = $this->pages->open($token) ?? abort(404);
        $sent = array_map(fn (string $name): string => is_string($request->post($name)) ? $request->post($name) : '',
            array_combine($names = ['answer', 'digits', 'fingerprint', 'code', 'name', 'reason', 'words', 'changes', 'picks', 'last'], $names));
        $isOurs = in_array($request->headers->get('Sec-Fetch-Site', 'same-origin'), ['same-origin', 'none'], true);
        if ($sent['answer'] === 'digits' && $isOurs) {
            $says = $this->pages->tryDigits($link, $sent['digits']);

            return $says === LockState::Open ? $this->after($request, $token, $link, $page, 'ask')->withCookie($this->pages->known($link))
                : $this->locked($request, $token, $link, $page, $says, 422);
        }
        $says = $this->pages->lock($link, $request);
        if ($says !== LockState::Open) {
            return $this->locked($request, $token, $link, $page, $says, 422);
        }
        $step = $sent['answer'] === 'no' ? 'no' : 'ask';
        $again = fn (string $note, int $status = 422): Response => $this->after($request, $token, $link, $page, $step, $note, $status);
        if ($sent['answer'] === 'opened') {
            // Its owner looking at it is nobody who opened it. The page needs no answer to this, so a no is as silent as a yes.
            if (! $isOurs || self::signedInAs($request, $link->user_id)) {
                return response()->noContent();
            }
            try {
                $this->pages->opened($link, $page, $sent['code']);
            } catch (Refused) {
                return response()->noContent();
            }

            return response()->noContent()->withCookie($this->pages->known($link));
        }
        if (! $isOurs) {
            return $again('again');
        }
        if (self::signedInAs($request, $link->user_id)) {
            return $again('own');
        }
        if (max(array_map(strlen(...), $sent)) > self::BYTES) {
            return $again('long');
        }
        $language = $this->language($request, $page->shown);

        try {
            $this->pages->answer($link, $page, $sent['code'], fn (Page $now, string $person, string $press, int $at): State => match ($sent['answer']) {
                'yes' => $now->yes($person, $sent['fingerprint'], $sent['name'], $press, $at, self::picksOf($sent['picks'])),
                'no' => $now->no($person, $sent['fingerprint'], $sent['reason'], $press, $at, mb_scrub($sent['words'])),
                'changes' => $now->ask($person, $sent['fingerprint'], self::changesOf($sent['changes'], $press), $sent['name'], $press, $at, self::picksOf($sent['picks'])),
                'back' => self::takeBack($now, $person, $sent['fingerprint'], $sent['last'], $at),
                default => throw new Refused(Reason::BadPress),
            });
        } catch (ThrottleRequestsException) {
            return $again('enough', 429);
        } catch (Refused $refused) {
            // Taken back or closed meanwhile: it is no page any more. Else as it stands there now, which may be another version.
            ['link' => $link, 'page' => $page] = $this->pages->open($token) ?? abort(404);
            // Pressed twice: it is taken back already.
            if ($refused->reason === Reason::NothingToTakeBack) {
                return $this->after($request, $token, $link, $page, 'ask');
            }
            [$note, $status] = self::REFUSED[$refused->reason->value] ?? ['again', 422];
            $step = $status === 409 ? 'ask' : $step;

            return $again($note, $status);
        }
        ['link' => $link, 'page' => $page] = $this->pages->open($token) ?? abort(404);

        return $this->after($request, $token, $link, $page, $sent['answer'] === 'back' ? 'ask' : 'done')->withCookie($this->pages->known($link));
    }

    /**
     * Takes back the answer [$last] that the opened page showed, by its hash, and no other: a press that comes a second time, or
     * from a page of before, must not take away what they answered since.
     */
    private static function takeBack(Page $page, string $person, string $seen, string $last, int $at): State
    {
        $stands = $page->answerOf($person)['hash'] ?? null;
        if ($page->fingerprint() !== $seen || ($stands !== null && $stands !== $last)) {
            throw new Refused(Reason::OldVersion);
        }

        return $page->takeAnswerBack($person, $at);
    }

    /**
     * What somebody asks to change. The ids are ours, never the browser's: two people must not be able to take the same one, and
     * a new line cannot take the place of another. The same press gives the same ids.
     *
     * @return array<mixed>
     */
    private static function changesOf(string $json, string $press): array
    {
        $changes = PageText::read($json);
        if (! is_array($changes) || ! array_is_list($changes) || ! array_all($changes, static fn (mixed $change): bool => is_array($change))) {
            throw new Refused(Reason::UnknownChange);
        }
        $ids = [];
        foreach ($changes as $n => $change) {
            $ids[is_string($change['id'] ?? null) ? $change['id'] : ''] = "c-{$press}-{$n}";
        }

        return array_map(static fn (array $change, int $n): array => [
            ...$change,
            'id' => "c-{$press}-{$n}",
            ...(is_array($change['line'] ?? null) ? ['line' => [...$change['line'], 'id' => "l-{$press}-{$n}"]] : []),
            ...(is_array($change['only_if'] ?? null) ? ['only_if' => array_map(static fn (mixed $other): string => is_string($other) && isset($ids[$other]) ? $ids[$other] : throw new Refused(Reason::BadCondition), $change['only_if'])] : []),
        ], $changes, array_keys($changes));
    }

    /** @return array<mixed> */
    private static function picksOf(string $json): array
    {
        $picks = $json === '' ? [] : PageText::read($json);

        return is_array($picks) ? $picks : throw new Refused(Reason::BadValue);
    }

    /** The page behind the lock: from whom it is, and four digits to type. Not one of its lines. */
    private function locked(Request $request, string $token, ClientAgreementLink $link, PageOnLink $page, LockState $says, int $status = 200): Response
    {
        $view = $this->frame($request, $token, $page);
        $tried = $request->isMethod('POST') && preg_match('/^\d{4}$/D', PageText::plainDigits((string) (is_string($request->post('digits')) ? $request->post('digits') : ''))) === 1;

        return response()->view('agreement.lock', [...$view, 'step' => 'lock', 'asks' => $says === LockState::Ask && $link->last4 !== null, 'note' => match (true) {
            $says === LockState::Wait => 'lock_wait',
            $says === LockState::Stopped => 'lock_stopped',
            $link->last4 === null => 'lock_none',
            default => $tried ? 'lock_wrong' : null,
        }], $status);
    }

    private function after(Request $request, string $token, ClientAgreementLink $link, PageOnLink $page, string $step, ?string $note = null, int $status = 200): Response
    {
        $view = $this->frame($request, $token, $page);
        $person = (string) $link->person;
        $said = self::saidOn($page->page, $person);
        $isAgreed = $page->page->state()->isAgreed();
        $answers = in_array($person, $page->page->others, true) && ! $isAgreed;
        $names = array_column($page->page->body()['people'], 'name', 'id')[$person];
        $words = self::words($view['language']);

        return response()->view('agreement.after', [
            ...$view,
            'step' => $answers || $step === 'done' ? $step : 'ask',
            'note' => $note ?? ($isAgreed && $step !== 'done' ? 'all_yes' : null),
            'fingerprint' => $page->page->fingerprint(),
            'code' => $this->links->code($link),
            'for' => str_replace(':person', "\u{2068}".($names[$view['language']] ?? $names['en'] ?? array_values($names)[0])."\u{2069}", $words['for']),
            'answers' => $answers,
            'said' => $said === null ? null : str_replace(':at', self::at($link, $said[1], $words), $words[$said[0]]),
            'answered' => $page->page->answerOf($person)['what'] ?? null,
            'last' => $page->page->answerOf($person)['hash'] ?? '',
            'isAgreed' => $isAgreed,
            'reasons' => Page::REASONS,
            // What they typed comes back only when it was not saved.
            'wrote' => $note === null ? [] : array_map(static fn (mixed $typed): string => is_string($typed) ? mb_substr(mb_scrub(substr($typed, 0, 4 * self::LETTERS_BACK)), 0, self::LETTERS_BACK) : '', $request->only(['name', 'reason', 'words'])),
            'letters' => self::LETTERS,
        ], $status);
    }

    /** @return array{0: string, 1: CarbonInterface}|null the sentence about what [$person] said to this version, and when */
    private static function saidOn(Page $page, string $person): ?array
    {
        $answer = $page->answerOf($person);

        return $answer === null ? null : [in_array($answer['what'], ['yes', 'signed'], true) ? 'was_yes' : 'was_different', Carbon::createFromTimestamp($answer['at'])];
    }

    /**
     * What every view of a page after a call needs.
     *
     * @return array<string, mixed>
     */
    private function frame(Request $request, string $token, PageOnLink $page): array
    {
        $language = $this->language($request, $page->shown);
        $words = self::words($language);
        $shown = $page->shown[$language];

        return [
            'address' => PageLinks::url($token),
            'shown' => $shown,
            'language' => $language,
            'languages' => self::languages($page->shown),
            'dir' => self::direction($language),
            'say' => fn (string $key): string => str_replace([':name', ':when'], ["\u{2068}".$shown['from']."\u{2069}", $shown['when']], $words[$key]),
            'line' => self::line(...),
        ];
    }

    // ---- An agreement --------------------------------------------------------------------------------------------------

    private function page(Request $request, string $token, ClientAgreementLink $link, AgreementOnPage $page, string $step, ?ClientAgreementAnswer $last, ?string $note = null, int $status = 200): Response
    {
        $language = $this->language($request, $page->shown);
        $words = self::words($language);
        $shown = $page->shown[$language];
        // A stranger's page: the name is somebody's words, kept apart from the sentence around it (its direction too).
        $say = fn (string $key): string => str_replace([':name', ':when', ':at'], ["\u{2068}".$shown['from']."\u{2069}", $shown['when'], $last === null ? '' : self::at($link, $last->created_at, $words)], $words[$key]);

        return response()->view('agreement.page', [
            'address' => ServerNames::onMain(fn (): string => url('/m/a/'.$token)),
            'page' => $page,
            'shown' => $shown,
            'language' => $language,
            'languages' => self::languages($page->shown),
            'dir' => self::direction($language),
            'step' => $step,
            'last' => $last,
            'note' => $note,
            'say' => $say,
            'line' => self::line(...),
            'code' => $step === 'done' ? null : $this->links->code($link),
            // What they wrote comes back only when it was not saved.
            'wrote' => $note !== null && is_string($request->post('words')) ? mb_substr(mb_scrub(substr($request->post('words'), 0, 4 * self::LETTERS_BACK)), 0, self::LETTERS_BACK) : '',
            'tapped' => $note !== null && is_string($request->post('line')) ? $request->post('line') : null,
            'letters' => self::LETTERS,
        ], $status);
    }

    /** A topic or a point, escaped. After Arabic letters a browser puts the % on the number's other side: there "50%" stands apart. */
    private static function line(string $text): HtmlString
    {
        return new HtmlString(preg_match('/\p{Arabic}/u', $text) === 1 ? (string) preg_replace('/\d[\d.,]*\s?%/', '<bdi>$0</bdi>', e($text)) : e($text));
    }

    /**
     * @param  Shown  $shown
     * @return array<string, string> the name of each of its languages, by language
     */
    private static function languages(array $shown): array
    {
        return array_map(fn (string $one): string => self::words($one)['language'], array_combine(array_keys($shown), array_keys($shown)));
    }

    /**
     * One of the card's languages: the one asked for, else the browser's, else the card's first.
     *
     * @param  Shown  $shown
     */
    private function language(Request $request, array $shown): string
    {
        $all = array_map(strval(...), array_keys($shown));
        $asked = $request->input('lang');
        if (is_string($asked) && in_array($asked, $all, true)) {
            return $asked;
        }
        foreach ($request->getLanguages() as $wanted) {
            if (in_array(strtolower(substr($wanted, 0, 2)), $all, true)) {
                return strtolower(substr($wanted, 0, 2));
            }
        }

        return $all[0];
    }

    /** @return array<string, string> the page's own words in [$language]; English for one it does not speak */
    private static function words(string $language): array
    {
        static $all = null;
        $all ??= require resource_path('views/agreement/words.php');

        return $all[substr($language, 0, 2)] ?? $all['en'];
    }

    private static function direction(string $language): string
    {
        return in_array(substr($language, 0, 2), self::RIGHT_TO_LEFT, true) ? 'rtl' : 'ltr';
    }

    /**
     * When an answer was saved, in the zone of the link's person, with the zone's name: "Tuesday 5 January 2027 at 8:14 AM
     * (United Kingdom Time)".
     *
     * @param  array<string, string>  $words
     */
    private static function at(ClientAgreementLink $link, CarbonInterface $at, array $words): string
    {
        $zone = app(SettingsRepository::class)->timezoneFor(User::query()->find($link->user_id));
        $local = $at->copy()->setTimezone($zone)->locale($words['code']);
        $name = IntlTimeZone::createTimeZone($zone)->getDisplayName(false, IntlTimeZone::DISPLAY_GENERIC_LOCATION, $words['code']);

        return $local->translatedFormat($words['at_format']).($name ? " ({$name})" : '');
    }

    /** A stranger's words as plain text: one kind of line end, no control characters; null when nothing is left. */
    private static function plain(string $words): ?string
    {
        $plain = trim((string) preg_replace('/[^\P{C}\n\t\x{200C}-\x{200F}]/u', '', str_replace(["\r\n", "\r"], "\n", mb_scrub($words))));

        return $plain === '' ? null : $plain;
    }

    /**
     * Whether this browser is signed in here as [$userId], who made the link: their own press is no client's answer. Read
     * from its cookies (the console's session, or "remember me"), as this page starts no session and sets no cookie.
     */
    private static function signedInAs(Request $request, int $userId): bool
    {
        $guard = Auth::guard('web');
        $remembered = self::cookie($request, $guard->getRecallerName());
        if ($remembered !== null && explode('|', $remembered)[0] === (string) $userId) {
            return true;
        }
        $id = self::cookie($request, (string) config('session.cookie'));
        if ($id === null) {
            return false;
        }
        $session = Session::driver();
        $session->setId($id);
        $session->start();

        return $session->getId() === $id && (string) $session->get($guard->getName()) === (string) $userId;
    }

    /** A cookie of ours, opened; null when it is not there or not ours. */
    private static function cookie(Request $request, string $name): ?string
    {
        $sent = $request->cookies->get($name);
        try {
            $plain = is_string($sent) ? Crypt::decrypt($sent, false) : null;
        } catch (DecryptException) {
            return null;
        }

        return is_string($plain) ? CookieValuePrefix::validate($name, $plain, Crypt::getAllKeys()) : null;
    }
}
