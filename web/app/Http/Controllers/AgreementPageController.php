<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ClientAgreementAnswer;
use App\Models\ClientAgreementLink;
use App\Models\User;
use App\Services\Madad\Agreed\Body;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\LockState;
use App\Services\Madad\Agreed\NotClear;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageCalendar;
use App\Services\Madad\Agreed\PageChanges;
use App\Services\Madad\Agreed\PageFields;
use App\Services\Madad\Agreed\PageLook;
use App\Services\Madad\Agreed\PageMarks;
use App\Services\Madad\Agreed\PageNews;
use App\Services\Madad\Agreed\PageOnLink;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\AgreementOnPage;
use App\Services\Madad\PageFiles;
use App\Services\Madad\PageLinks;
use App\Services\Madad\Sending\Preview;
use App\Services\Madad\Signing\Signatures;
use App\Services\SettingsRepository;
use App\Support\ServerNames;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Cookie\CookieValuePrefix;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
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
 * A page after a call (AG-02) stands at the same address with a shorter key: what can be pressed is more (PageLinks,
 * Agreed\Page), and it has a look of its own (Agreed\PageLook, AG-07). It has a lock and one cookie, which only a POST sets.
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

    /** After these refusals the sheet they stood on comes back with what they typed. After every other one: the page as it stands now. */
    private const ON_THE_SHEET = ['no_name', 'long_name', 'no_reason', 'no_question', 'long', 'again'];

    /** And these keep the list of changes, which is not saved anywhere else: whatever is wrong with it, they can repair it. */
    private const ON_THE_LIST = [...self::ON_THE_SHEET, 'too_big', 'same', 'differ', 'enough', 'not_kept', 'file_many', 'file_gone'];

    /** Why a file did not get into the list. */
    private const MISSED = ['file_kind', 'file_big', 'file_full', 'file_again'];

    /** The steps that say something about one version of the page: another one came meanwhile, and it is to be read first. */
    private const SHEETS = ['yes', 'no', 'change', 'line', 'question'];

    /** So much of a page's fingerprint its buttons carry, to know which text was read. */
    private const SEEN = 16;

    private const RIGHT_TO_LEFT = ['ar', 'fa', 'he', 'ur'];

    public function __construct(private readonly AgreementLinks $links, private readonly PageLinks $pages, private readonly PageFiles $files) {}

    public function show(Request $request, string $token): Response
    {
        if (PageLinks::isOne($token)) {
            ['link' => $link, 'page' => $page] = $this->pages->open($token) ?? abort(404);
            $says = $this->pages->lock($link, $request);

            if ($says !== LockState::Open) {
                return $this->locked($request, $token, $link, $page, $says);
            }
            $line = $request->query('edit'); // the pencil of a line

            return is_string($line) && PageFields::line($page->page, $line) !== null ? $this->after($request, $token, $link, $page, 'line', which: $line)
                : $this->after($request, $token, $link, $page, is_string($request->query('step')) ? $request->query('step') : 'ask');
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

        // Another website sent it, not our page.
        if (! self::isOurs($request)) {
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

            return match (true) {
                $says !== LockState::Open => $this->locked($request, $token, $link, $page, $says),
                $request->query('as') === 'calendar' => $this->calendar($request, $token, $link, $page),
                default => $this->record(PageLook::copy($page->page, (string) $link->person, array_keys($page->shown)), $page->page->version(), $page->page->fingerprint(),
                    fn (array $words, string $language): ?string => implode(' ', self::standing($link, $page->page, new PageLook($page->page, (string) $link->person, $language), $words)) ?: null),
            };
        }
        ['link' => $link, 'page' => $page] = $this->links->open($token) ?? abort(404);
        $last = $this->links->lastAnswer($link, $page);

        return $this->record($page->shown, $page->version, $page->fingerprint, fn (array $words): ?string => $last === null ? null : str_replace(':at', self::at($link, $last->created_at, $words), $words[$last->answer === 'yes' ? 'was_yes' : 'was_different']));
    }

    /**
     * @param  Shown  $all
     * @param  Closure(array<string, string>, string): ?string  $answered  what was answered and when, in the words of a language
     */
    private function record(array $all, int $version, string $fingerprint, Closure $answered): Response
    {
        $parts = [];
        foreach ($all as $language => $shown) {
            $words = self::words((string) $language);
            $parts[(string) $language] = ['shown' => $shown, 't' => $words, 'dir' => self::direction((string) $language),
                'answered' => $answered($words, (string) $language)];
        }

        return response()->view('agreement.copy', ['parts' => $parts, 'version' => $version, 'fingerprint' => $fingerprint, 'line' => self::line(...)])
            ->header('Content-Disposition', 'attachment; filename="agreement-record.html"');
    }

    // ---- A page after a call -------------------------------------------------------------------------------------------

    /**
     * One press on a page after a call: `digits` for the lock, `opened` when the page was really on a screen, the answers `yes`,
     * `no`, `changes` and `back` (take my answer back), and `do`, which only shows the next step of their changes and saves nothing.
     */
    private function press(Request $request, string $token): Response
    {
        ['link' => $link, 'page' => $page] = $this->pages->open($token) ?? abort(404);
        $sent = array_map(fn (string $name): string => is_string($request->post($name)) ? $request->post($name) : '',
            array_combine($names = ['answer', 'digits', 'fingerprint', 'code', 'name', 'reason', 'words', 'changes', 'picks', 'files', 'last', 'step', 'do'], $names));
        $isOurs = self::isOurs($request);
        if ($sent['answer'] === 'digits' && $isOurs) {
            $says = $this->pages->tryDigits($link, $sent['digits']);

            return $says === LockState::Open ? $this->after($request, $token, $link, $page, 'ask')->withCookie($this->pages->known($link))
                : $this->locked($request, $token, $link, $page, $says, 422);
        }
        $says = $this->pages->lock($link, $request);
        if ($says !== LockState::Open) {
            return $this->locked($request, $token, $link, $page, $says, 422);
        }
        $sheet = match ($sent['answer']) {
            'yes' => 'yes',
            'no' => $sent['step'] === 'question' ? 'question' : 'no',
            'changes' => 'change',
            default => 'ask',
        };
        $again = function (string $note, int $status = 422) use ($request, $token, &$link, &$page, $sheet): Response {
            $note = $note === 'long' && $sheet === 'yes' ? 'long_name' : $note;

            return $this->after($request, $token, $link, $page, in_array($note, $sheet === 'change' ? self::ON_THE_LIST : self::ON_THE_SHEET, true) ? $sheet : 'ask', $note, $status);
        };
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
            return $again('own_here');
        }
        if (max(array_map(strlen(...), $sent)) > self::BYTES) {
            return $again('long');
        }
        if ($sent['do'] !== '') {
            return $this->toChange($request, $token, $link, $page, $sent['do']);
        }
        // "This is not what we said" leads to the changes, and a question needs its words.
        if ($sent['answer'] === 'no' && $sent['step'] !== '' && self::plain($sent['words']) === null) {
            if ($sent['step'] === 'question') {
                return $again('no_question');
            }
            if ($sent['reason'] === Page::REASONS[0]) {
                return $this->after($request, $token, $link, $page, 'change');
            }
        }

        try {
            $this->pages->answer($link, $page, $sent['code'], fn (Page $now, string $person, string $press, int $at): State => match ($sent['answer']) {
                'yes' => $now->yes($person, $sent['fingerprint'], $sent['name'], $press, $at, self::picksOf($sent['picks'])),
                'no' => $now->no($person, $sent['fingerprint'], $sent['reason'], $press, $at, mb_scrub($sent['words'])),
                'changes' => $this->ask($link, $sent['files'], $now, $press, static fn (): State => $now->ask($person, $sent['fingerprint'],
                    self::changesOf($now, $sent['fingerprint'], $sent['changes'], $press), $sent['name'], $press, $at, self::picksOf($sent['picks']))),
                'back' => self::takeBack($now, $person, $sent['fingerprint'], $sent['last'], $at),
                default => throw new Refused(Reason::BadPress),
            });
        } catch (ThrottleRequestsException) {
            return $again('enough', 429);
        } catch (NotClear $notClear) {
            return $again($notClear->note);
        } catch (Refused $refused) {
            // Taken back or closed meanwhile: it is no page any more. Else as it stands there now, which may be another version.
            ['link' => $link, 'page' => $page] = $this->pages->open($token) ?? abort(404);
            // Pressed twice: it is taken back already.
            if ($refused->reason === Reason::NothingToTakeBack) {
                return $this->after($request, $token, $link, $page, 'ask');
            }
            [$note, $status] = self::REFUSED[$refused->reason->value] ?? ['again', 422];

            return $again($note, $status);
        }
        ['link' => $link, 'page' => $page] = $this->pages->open($token) ?? abort(404);
        // An old press that came again: it was saved in its time, and does not stand here any more. No "thank you" for it.
        if ($sent['answer'] !== 'back' && $page->page->fingerprint() !== $sent['fingerprint'] && ! $page->page->state()->isAgreed()) {
            return $this->after($request, $token, $link, $page, 'ask', 'changed', 409);
        }

        return $this->after($request, $token, $link, $page, $sent['answer'] === 'back' ? 'ask' : 'done')->withCookie($this->pages->known($link));
    }

    /**
     * Their changes, and the files that came with them: both are saved, or neither is. A press that was saved before moves no file.
     *
     * @param  Closure(): State  $press
     */
    private function ask(ClientAgreementLink $link, string $files, Page $page, string $id, Closure $press): State
    {
        $before = count($page->events());
        $state = $press();
        if (count($page->events()) > $before) {
            $this->files->send($link, self::filesOf($files), $id);
        }

        return $state;
    }

    /** @return list<string> the ids of files in the field of a form */
    private static function filesOf(string $field): array
    {
        preg_match_all('/\b[0-9a-z]{26}\b/', $field, $ids);

        return array_values(array_unique($ids[0]));
    }

    /**
     * The next step of somebody who collects changes. [$do] is what they pressed: `line:` opens the sheet of a line and `new` an
     * empty one, `put:` and `out:` take that line into the list, `drop:` and `unpick:` take it out again, `file:` and `nofile:` do
     * that with files, `list` shows the list and `question` the sheet for a question. The list came with the press and goes back
     * with the page.
     */
    private function toChange(Request $request, string $token, ClientAgreementLink $link, PageOnLink $page, string $do): Response
    {
        $files = null;
        $show = function (string $step, ?PageChanges $list, ?string $note = null, string $which = '', ?array $typed = null) use ($request, $token, $link, $page, &$files): Response {
            return $this->after($request, $token, $link, $page, $step, $note, $note === null || $note === 'gone_too' ? 200 : 422, $list, $which, $typed, $files);
        };
        [$what, $which] = [...explode(':', $do, 2), ''];
        $typed = self::typedIn($request);
        try {
            $list = self::listOf($request, $page->page);
        } catch (Refused) {
            return $show('change', null, 'not_kept');
        }
        if ($what === 'file' || $what === 'nofile') {
            $files = self::filesOf(is_string($request->post('files')) ? $request->post('files') : '');
            $named = self::filesOf($which);
            if ($what === 'file') {
                $all = $this->files->ready($link, [...$files, ...array_diff($named, $files)])->pluck('id')->all();
                $files = array_slice($all, 0, PageFiles::MOST);

                // One of those they chose did not arrive, and the page's script says why.
                $missed = $request->post('missed');

                return $show('change', $list, count($all) > PageFiles::MOST ? 'file_many' : (in_array($missed, self::MISSED, true) ? $missed : null));
            }
            $files = array_values(array_diff($files, $named));
            $file = AgreementLinks::pressOf($link, is_string($request->post('code')) ? $request->post('code') : '') === null ? null : $this->files->find($link, $named[0] ?? '');
            if ($file !== null) {
                $this->files->erase($file);
            }

            return $show('change', $list);
        }
        $language = self::languageOf($request, $link, $page);
        try {
            $next = match ($what) {
                'put' => PageFields::put($list, $which, $typed, $language),
                'out' => PageFields::out($list, $which, $typed),
                'drop' => PageFields::dropped($list, $which),
                'unpick' => PageFields::unpicked($list, $which),
                default => $list,
            };
        } catch (NotClear $notClear) {
            // What stays because others lean on it is said above the list; everything else in the sheet of its line.
            return in_array($what, ['drop', 'unpick'], true) ? $show('change', $list, $notClear->note) : $show('line', $list, $notClear->note, $which, $typed);
        } catch (Refused) {
            return $show('change', $list, 'not_kept');
        }

        return match ($what) {
            'line', 'new' => $show('line', $next, null, $which),
            'question' => $show('question', $next),
            default => $show('change', $next, count($list->changes) - count($next->changes) > 1 ? 'gone_too' : null),
        };
    }

    /**
     * What somebody typed for one line, each field cut to what can come back into it.
     *
     * @return array<string, string|list<string>>
     */
    private static function typedIn(Request $request): array
    {
        $all = $request->post('f');
        $all = is_array($all) ? $all : [];
        $typed = array_map(self::cut(...), array_filter(array_intersect_key($all, array_flip(PageFields::NAMES)), is_string(...)));
        $only = is_array($all['only_if'] ?? null) ? array_values(array_filter($all['only_if'], is_string(...))) : [];

        return [...$typed, 'only_if' => array_slice($only, 0, PageChanges::MOST)];
    }

    private static function cut(string $typed): string
    {
        return mb_substr(mb_scrub(substr($typed, 0, 4 * self::LETTERS_BACK)), 0, self::LETTERS_BACK);
    }

    /** The list of changes that came with a press. */
    private static function listOf(Request $request, Page $page): PageChanges
    {
        return PageChanges::read($page, is_string($request->post('changes')) ? $request->post('changes') : '', self::picksOf(is_string($request->post('picks')) ? $request->post('picks') : ''));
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
    private static function changesOf(Page $page, string $seen, string $json, string $press): array
    {
        $changes = PageText::read($json);
        if (! is_array($changes) || ! array_is_list($changes) || ! array_all($changes, static fn (mixed $change): bool => is_array($change))) {
            throw new Refused(Reason::UnknownChange);
        }
        $ids = [];
        foreach ($changes as $n => $change) {
            $ids[is_string($change['id'] ?? null) ? $change['id'] : ''] = "c-{$press}-{$n}";
        }

        $changes = array_map(static fn (array $change, int $n): array => [
            ...$change,
            'id' => "c-{$press}-{$n}",
            ...(is_array($change['line'] ?? null) ? ['line' => [...$change['line'], 'id' => "l-{$press}-{$n}"]] : []),
            ...(is_array($change['only_if'] ?? null) ? ['only_if' => array_map(static fn (mixed $other): string => is_string($other) && isset($ids[$other]) ? $ids[$other] : throw new Refused(Reason::BadCondition), $change['only_if'])] : []),
        ], $changes, array_keys($changes));

        // What is no list for the page is none for its answer either. An old press may be about the version of before.
        return $page->fingerprint() === $seen ? PageChanges::of($page, $changes, [])->changes : $changes;
    }

    /** @return array<mixed> */
    private static function picksOf(string $json): array
    {
        $picks = match (true) {
            strlen($json) > self::BYTES => throw new Refused(Reason::TooMuch),
            $json === '' => [],
            default => PageText::read($json),
        };

        return is_array($picks) ? $picks : throw new Refused(Reason::BadValue);
    }

    /** The page behind the lock: from whom it is, and four digits to type. Not one of its lines. */
    private function locked(Request $request, string $token, ClientAgreementLink $link, PageOnLink $page, LockState $says, int $status = 200): Response
    {
        $tried = $request->isMethod('POST') && preg_match('/^\d{4}$/D', PageText::plainDigits((string) (is_string($request->post('digits')) ? $request->post('digits') : ''))) === 1;

        return response()->view('agreement.lock', [...$this->frame($request, $token, $link, $page), 'asks' => $says === LockState::Ask && $link->last4 !== null, 'note' => match (true) {
            $says === LockState::Wait => 'lock_wait',
            $says === LockState::Stopped => 'lock_stopped',
            $link->last4 === null => 'lock_none',
            default => $tried ? 'lock_wrong' : null,
        }], $status);
    }

    /** The calendar file of a page everybody said yes to. Before that, or without a day in it: the page itself. */
    private function calendar(Request $request, string $token, ClientAgreementLink $link, PageOnLink $page): Response
    {
        $look = new PageLook($page->page, (string) $link->person, self::languageOf($request, $link, $page));
        if ($look->days() === [] || ! Signatures::areWhole($page->page)) {
            return $this->after($request, $token, $link, $page, 'done');
        }

        return response(PageCalendar::of($look, $link->agreement_id, $page->page->version(), self::agreedAt($page->page)))
            ->withHeaders(['Content-Type' => 'text/calendar; charset=utf-8', 'Content-Disposition' => 'attachment; filename="dates.ics"']);
    }

    /**
     * The page as its reader finds it now. [$step] is what they pressed last: `yes` (one last look), `no`, `change` (their list of
     * changes), `line` (the line [$which] and what it should say, with what they [$typed]), `question`, `done`, else the page to
     * read. A step that is not theirs to take gives the page to read.
     *
     * @param  PageChanges|null  $list  null: the one that came with the press, else what they sent before
     * @param  array<string, string|list<string>>|null  $typed
     * @param  list<string>|null  $files  as the list
     */
    private function after(Request $request, string $token, ClientAgreementLink $link, PageOnLink $page, string $step, ?string $note = null, int $status = 200, ?PageChanges $list = null, string $which = '', ?array $typed = null, ?array $files = null): Response
    {
        $now = $page->page;
        $person = (string) $link->person;
        $answer = $now->answerOf($person)['what'] ?? null;
        // A signature that was changed or is gone: then nothing here says signed or agreed, and nobody can answer it.
        $isWhole = Signatures::areWhole($now);
        $isAgreed = $isWhole && $now->state()->isAgreed();
        $answers = $isWhole && in_array($person, $now->others, true) && ! $isAgreed;
        $isLate = $answers && now()->getTimestamp() - self::sentAt($now) > Page::ANSWER_DAYS * 86_400;
        $mayYes = $answers && ! $isLate && $answer !== 'yes' && $now->kind === Kind::Confirm;
        // The buttons, the languages and every sheet say which text was read. Another one came meanwhile: that one is to be read
        // first, whatever else was wrong with the press.
        $seen = substr($now->fingerprint(), 0, self::SEEN);
        $isPress = $request->isMethod('POST');
        $read = match (true) {
            ! $isPress => $request->query('seen'),
            in_array($step, self::SHEETS, true) => $request->post('fingerprint') === $now->fingerprint() ? $seen : '',
            default => $seen,
        };
        if ($answers && $read !== $seen && ($read !== null || $step === 'yes')) {
            [$step, $note, $status] = ['ask', $read === null ? $note : 'changed', $isPress ? 409 : $status];
        }
        $step = match (true) {
            $step === 'yes' && $mayYes, $step !== 'yes' && in_array($step, self::SHEETS, true) && $answers, $step === 'done' && $isWhole && ($isAgreed || $answer !== null) => $step,
            default => 'ask',
        };

        $view = $this->frame($request, $token, $link, $page);
        $pick = self::picked($request, $now);
        $picks = PageLook::picks($now, $pick);
        // On the page to read a question stays where it stands, with their answer in it. The sheets show what the yes would be for.
        $look = new PageLook($now, $person, $view['language'], $step === 'ask' ? [] : $picks);
        $words = self::words($view['language']);
        $news = $step === 'ask' && $answers && $answer === null && ! $isLate ? PageNews::of($now, $person, $view['language'], $now->kind === Kind::Agreement ? self::textOpen($request) : '') : null;
        $sent = $answers ? PageChanges::sent($now, $person) : PageChanges::none($now);
        $list = match (true) {
            in_array($step, ['change', 'line', 'question'], true) => $list ?? self::listToGoOn($request, $now, $sent, $picks),
            $step === 'done' => $sent,
            default => PageChanges::none($now),
        };
        $sentFiles = $sent->changes === [] ? collect() : $this->files->sentWith($link, $now->answerOf($person)['press'] ?? '');
        $files ??= $isPress && is_string($request->post('files')) ? self::filesOf($request->post('files')) : null;
        $files = $files === null || $step === 'done' ? $sentFiles : $this->files->ready($link, $files);
        $named = $isPress && is_string($request->post('name')) ? self::cut($request->post('name')) : '';
        $marks = $list->changes !== [] || in_array($step, ['change', 'line'], true) ? new PageMarks($list, $person, $view['language']) : null;
        $sheet = $step === 'line' ? $marks?->sheet($which, $typed) : null;
        $step = $step === 'line' && $sheet === null ? 'change' : $step;

        return response()->view('agreement.after', [
            ...$view,
            'list' => $list,
            'marks' => $marks,
            'sheet' => $sheet,
            'isSent' => $answer === 'changes' && $list->isSame($sent) && $files->pluck('id')->all() === $sentFiles->pluck('id')->all(),
            'files' => $files,
            'mostFiles' => PageFiles::MOST,
            'numbers' => array_flip(array_column($now->body()['points'], 'id')),
            'look' => $look,
            'news' => $news,
            'step' => $step,
            'note' => $note,
            'title' => ! $isWhole ? $words['not_whole_title'] : str_replace(':person', "\u{2068}".$look->reader()."\u{2069}", $words['is_right']),
            'when' => str_replace(':when', $look->call(), $words['our_call']),
            'version' => $now->version(),
            'toSign' => $now->kind === Kind::Agreement,
            'fingerprint' => $now->fingerprint(),
            'code' => $this->links->code($link),
            'seen' => $seen,
            'pick' => $pick,
            'picks' => json_encode($step === 'yes' ? $picks : $list->picks + ($step === 'no' ? $picks : []), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'answers' => $answers,
            'mayYes' => $mayYes,
            'answered' => $answer,
            'last' => $now->answerOf($person)['hash'] ?? '',
            'signed' => $now->answerOf($person)['data']['name'] ?? '',
            // It goes with them from step to step, until it is sent.
            'named' => $named,
            'standing' => self::standing($link, $now, $look, $words),
            'info' => match (true) {
                ! $isWhole => 'not_whole',
                $isAgreed => $now->kind === Kind::Agreement ? 'all_signed' : 'all_yes',
                $isLate => 'late',
                ! $answers => 'reader',
                default => null,
            },
            'isAgreed' => $isAgreed,
            'isForTwo' => self::isForTwo($now, $person),
            'reasons' => Page::REASONS,
            // What they typed comes back only when it was not saved.
            'wrote' => match (true) {
                // A question that they began to write as a change.
                $step === 'question' && $note === null => ['words' => self::typedIn($request)['text'] ?? ''],
                // Somebody who gave their name to an earlier version of this page does not type it again. They can change it.
                $note === null => $step === 'yes' && array_any($now->events(), static fn (array $one): bool => $one['who'] === $person && in_array($one['what'], ['yes', 'changes'], true)) ? ['name' => $look->reader()] : [],
                default => array_map(static fn (mixed $typed): string => is_string($typed) ? self::cut($typed) : '', $request->only(['name', 'reason', 'words'])),
            },
            'letters' => self::LETTERS,
        ], $status);
    }

    /** How the fingerprint of the text begins that this browser had open. */
    private static function textOpen(Request $request): string
    {
        $open = $request->isMethod('POST') ? $request->post('fingerprint') : $request->query('seen');

        return is_string($open) ? substr($open, 0, self::SEEN) : '';
    }

    /**
     * The list a step begins with: the one that came with the press, else what they sent before with what they picked since.
     *
     * @param  array<string, array<string, int|string>>  $picks
     */
    private static function listToGoOn(Request $request, Page $page, PageChanges $sent, array $picks): PageChanges
    {
        if ($request->isMethod('POST') && is_string($request->post('changes')) && $request->post('changes') !== '') {
            try {
                return self::listOf($request, $page);
            } catch (Refused) {
                // It could not be sent either: they begin again.
            }
        }
        foreach ($picks as $line => $value) {
            $sent = $sent->ofLine((string) $line) === null ? $sent->withPick((string) $line, $value) : $sent;
        }

        return $sent;
    }

    /**
     * The offered answers they picked and did not confirm yet, by number: from the address, or from the form that came back. What this
     * page does not offer is no pick.
     *
     * @return array<string, string>
     */
    private static function picked(Request $request, Page $page): array
    {
        try {
            return PageLook::numbers($page, $request->isMethod('POST') ? Body::picks(self::picksOf(is_string($request->post('picks')) ? $request->post('picks') : '')) : PageLook::picks($page, $request->query('pick')));
        } catch (Refused) {
            return [];
        }
    }

    /**
     * What stands here about the answer of [$look]'s reader, and when it was given: everybody's yes, else their own answer. Nothing
     * about anybody else's.
     *
     * @param  array<string, string>  $words
     * @return array{}|array{0: string, 1: string}
     */
    private static function standing(ClientAgreementLink $link, Page $page, PageLook $look, array $words): array
    {
        if (! Signatures::areWhole($page)) {
            return [];
        }
        $zone = app(SettingsRepository::class)->timezoneFor(User::query()->find($link->user_id));
        if ($page->state()->isAgreed()) {
            $key = ($page->kind === Kind::Agreement ? 'signed_both' : (self::isForTwo($page, (string) $link->person) ? 'agreed_both' : 'agreed_all')).($page->version() === 1 ? '' : '_version');

            return [str_replace(':version', (string) $page->version(), $words[$key]), $look->at(self::agreedAt($page), $zone)];
        }
        $answer = $page->answerOf((string) $link->person);
        if ($answer === null) {
            return [];
        }
        $reason = array_search($answer['data']['reason'] ?? null, Page::REASONS, true);

        return [match ($answer['what']) {
            'yes', 'signed' => str_replace(':signed', "\u{2068}".($answer['data']['name'] ?? '')."\u{2069}", $words['said_yes']),
            'no' => str_replace(':reason', $words['reason_'.(int) $reason], $words['said_no']),
            default => str_replace(':name', "\u{2068}".$look->from()."\u{2069}", $words['said_changes']),
        }, $look->at($answer['at'], $zone)];
    }

    /** Whether the yes of [$person] and of the page's owner are all it needs. Somebody who only reads never said yes. */
    private static function isForTwo(Page $page, string $person): bool
    {
        return $page->others === [$person];
    }

    /** When everybody had said yes: nothing comes after it. */
    private static function agreedAt(Page $page): int
    {
        return array_last($page->events())['at'] ?? 0;
    }

    /** When the version that stands there now was sent. */
    private static function sentAt(Page $page): int
    {
        return array_last(array_filter($page->events(), static fn (array $event): bool => $event['what'] === 'sent' && $event['version'] === $page->version()))['at'] ?? now()->getTimestamp();
    }

    /**
     * What every view of a page after a call needs.
     *
     * @return array<string, mixed>
     */
    private function frame(Request $request, string $token, ClientAgreementLink $link, PageOnLink $page): array
    {
        $language = self::languageOf($request, $link, $page);
        $words = self::words($language);
        $shown = $page->shown[$language];

        return [
            'address' => PageLinks::url($token),
            'language' => $language,
            'languages' => self::languages($page->shown),
            'dir' => self::direction($language),
            'preview' => Preview::of($page->page, $link->language),
            'say' => fn (string $key): string => str_replace(':name', "\u{2068}".$shown['from']."\u{2069}", $words[$key]),
        ];
    }

    /** The language that was asked for, else the one its owner chose for this person, else as for every page. */
    private static function languageOf(Request $request, ClientAgreementLink $link, PageOnLink $page): string
    {
        $asked = $request->input('lang');

        return isset($page->shown[$link->language]) && ! (is_string($asked) && isset($page->shown[$asked])) ? (string) $link->language : self::language($request, $page->shown);
    }

    // ---- An agreement --------------------------------------------------------------------------------------------------

    private function page(Request $request, string $token, ClientAgreementLink $link, AgreementOnPage $page, string $step, ?ClientAgreementAnswer $last, ?string $note = null, int $status = 200): Response
    {
        $language = self::language($request, $page->shown);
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
    private static function language(Request $request, array $shown): string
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

    /** Whether our own page sent it, and not another website. (Older browsers do not say; they still need the page's code.) */
    public static function isOurs(Request $request): bool
    {
        return in_array($request->headers->get('Sec-Fetch-Site', 'same-origin'), ['same-origin', 'none'], true);
    }

    /** The sentence [$key] for whoever reads [$page] in the language of [$request]. */
    public static function sentence(string $key, Request $request, ClientAgreementLink $link, PageOnLink $page): string
    {
        return self::words(self::languageOf($request, $link, $page))[$key];
    }

    /**
     * Whether this browser is signed in here as [$userId], who made the link: their own press is no client's answer. Read
     * from its cookies (the console's session, or "remember me"), as this page starts no session and sets no cookie.
     */
    public static function signedInAs(Request $request, int $userId): bool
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
