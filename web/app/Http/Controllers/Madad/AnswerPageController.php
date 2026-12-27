<?php

declare(strict_types=1);

namespace App\Http\Controllers\Madad;

use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Filament\Resources\Clients\ClientResource;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\NotClear;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageChanges;
use App\Services\Madad\Agreed\PageFields;
use App\Services\Madad\Agreed\PageLook;
use App\Services\Madad\Agreed\PageMarks;
use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\Answering\AnswerPage;
use App\Services\Madad\Answering\AnswerWords;
use App\Services\Madad\Answering\CannotAnswer;
use App\Services\Madad\Signing\AgreementMaker;
use App\Services\Madad\Signing\Signatures;
use App\Services\Madad\Signing\SignSwitch;
use App\Services\SettingsRepository;
use App\Services\Storage\RecordingFiles;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\Workspaces;
use Closure;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use IntlDateFormatter;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The answer to a page after a call (docs/MADAD_API.md, AG-09), for the person whose page it is and for nobody else: what the other
 * side wants to change, one by one, or why they said no, and what is true once both said yes. Opening it changes nothing; each POST
 * is one press, and a step of the owner's own changes comes back as a page of its own. Whole without a script.
 *
 * An agreement to sign is answered here in the same way. Whatever needs its owner's signature, or has every signature, stands on
 * the page "Sign" (SignPageController), so this one leads there.
 *
 * @phpstan-import-type Typed from PageFields
 */
final class AnswerPageController extends Controller
{
    private const PRIVATE = ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer'];

    /** The steps of the owner's own changes: each one shows the next page and saves nothing. */
    private const STEPS = ['change', 'line', 'new', 'put', 'out', 'drop'];

    public function __construct(private readonly Workspaces $workspaces, private readonly SettingsRepository $settings, private readonly SignSwitch $signs) {}

    public function show(Request $request, string $page): Response|RedirectResponse
    {
        $answer = $this->answerPage($request, $page);

        return self::standsWithSign($answer->page) && ! (self::isNotSentAgain($answer->page) && $request->query('show') === 'change') ? $this->toSignPage($request, $page) : $this->view($request, $answer);
    }

    /** An agreement that waits for its owner's signature, has all of them, or has one that is not whole. */
    private static function standsWithSign(Page $page): bool
    {
        return $page->kind === Kind::Agreement && ($page->state() === State::Draft || $page->state()->isAgreed() || ! Signatures::areWhole($page));
    }

    /** Its next version waits for the signature of its owner, or to be sent: they can still change it, and that makes one more. */
    private static function isNotSentAgain(Page $page): bool
    {
        return $page->kind === Kind::Agreement && $page->state() === State::Draft && $page->wasSent() && Signatures::areWhole($page);
    }

    public function press(Request $request, string $page): Response|RedirectResponse
    {
        $answer = $this->answerPage($request, $page);
        // After that, so nobody else learns from a 403 that this page is there.
        abort_unless(ConsoleAccess::full(), 403);
        [$what, $which] = [...explode(':', self::text($request, 'do'), 2), ''];
        if (self::standsWithSign($answer->page) && ! (self::isNotSentAgain($answer->page) && in_array($what, [...self::STEPS, 'send_new'], true))) {
            return $this->toSignPage($request, $page);
        }
        if (in_array($what, self::STEPS, true)) {
            return $this->step($request, $answer, $what, $which);
        }
        // Only the owner makes a new version. There is one more than in this form: by its first press, or from another window.
        if (in_array($what, ['reply', 'send_new'], true) && $answer->page->version() > (int) self::text($request, 'version')) {
            return $this->back($request, $answer, 'already');
        }
        $seen = self::text($request, 'seen');
        $list = null;
        try {
            $list = $what === 'send_new' ? self::listOf($request, $answer) : null;
            $after = $list !== null ? $answer->sendNew($list, $seen, self::text($request, 'sure')) : match ($what) {
                'reply' => $answer->reply(self::strings($request->post('a')), self::offers($request), $seen, self::text($request, 'note'), self::text($request, 'sure'), $this->language($request)),
                'take_back', 'close' => $answer->end($seen, $what === 'take_back'),
                default => throw new NotFoundHttpException,
            };
        } catch (CannotAnswer $no) {
            // Somebody was quicker: what they typed was for another page, so the new one is read first.
            return in_array($no->word, ['changed', 'over'], true) ? $this->view($request, $this->answerPage($request, $page), $no, status: 409) : $this->view($request, $answer, $no, $list !== null ? 'change' : '', $list, status: 422);
        } catch (Refused) {
            return $this->view($request, $this->answerPage($request, $page), new CannotAnswer('not_sent'), status: 422);
        }

        if (self::standsWithSign($after)) {
            return $this->toSignPage($request, $page);
        }

        return $this->back($request, $answer, match (true) {
            $what === 'take_back' || $what === 'close' => null,
            $after->state()->isAgreed() => 'now_agreed',
            default => 'now_sent',
        });
    }

    /** A file the other side sent with their answer. It was never read here, so it is only ever saved, not opened in the browser. */
    public function file(Request $request, RecordingFiles $store, string $page, string $file): StreamedResponse
    {
        $found = $this->answerPage($request, $page)->file($file) ?? throw new NotFoundHttpException;
        $path = (string) $found->path;
        $store->exists($path) || throw new NotFoundHttpException;

        return response()->streamDownload(static function () use ($store, $path, $found): void {
            $out = fopen('php://output', 'wb');
            $out !== false && $store->decryptToStream($path, $out, $found->id);
        }, $found->name, self::PRIVATE + ['Content-Type' => 'application/octet-stream', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "default-src 'none'; sandbox"]);
    }

    // ---- The owner's own changes --------------------------------------------------------------------------------------

    /** A step of the list the owner collects before they send the page again. It travels in the page, as the other side's does. */
    private function step(Request $request, AnswerPage $answer, string $what, string $which): Response
    {
        if (self::text($request, 'seen') !== $answer->page->standing()) {
            return $this->view($request, $answer, new CannotAnswer('changed'), status: 409);
        }
        $language = $this->language($request);
        // Theirs is always "I want": a line they add is marked as added after the call, because nobody looked whether it was said.
        $typed = [...self::fields($request->post('f')), 'why' => 'want'];
        $list = PageChanges::none($answer->page);
        try {
            $list = self::listOf($request, $answer);
            $next = match ($what) {
                'put' => PageFields::put($list, $which, $typed, $language),
                'out' => PageFields::out($list, $which, $typed),
                'drop' => PageFields::dropped($list, $which),
                default => $list,
            };
        } catch (NotClear $notClear) {
            return $this->view($request, $answer, new CannotAnswer($notClear->note), in_array($what, ['put', 'out'], true) ? 'line' : 'change', $list, $which, $typed, 422);
        } catch (Refused|CannotAnswer) {
            return $this->view($request, $answer, new CannotAnswer('not_sent'), 'change', $list, status: 422);
        }

        return $this->view($request, $answer, null, in_array($what, ['line', 'new'], true) ? 'line' : 'change', $next, $what === 'new' ? '' : $which);
    }

    private static function listOf(Request $request, AnswerPage $answer): PageChanges
    {
        try {
            return PageChanges::read($answer->page, self::text($request, 'list'), []);
        } catch (Refused) {
            throw new CannotAnswer('not_sent');
        }
    }

    // ---- What is shown ------------------------------------------------------------------------------------------------

    private function answerPage(Request $request, string $page): AnswerPage
    {
        $user = $this->user($request);

        $workspaceId = $this->workspace($user);
        $answer = AnswerPage::of($page, $workspaceId, $user) ?? throw new NotFoundHttpException;

        // Its next version could not be signed.
        return $answer->page->kind === Kind::Agreement && ! $this->signs->isOn($user, $workspaceId) ? throw new NotFoundHttpException : $answer;
    }

    private function workspace(User $user): int
    {
        return (int) ($this->workspaces->current($user)->id ?? throw new NotFoundHttpException);
    }

    private function toSignPage(Request $request, string $page): RedirectResponse
    {
        return redirect()->to($this->signAddress($request, $page), 303)->withHeaders(self::PRIVATE);
    }

    private function signAddress(Request $request, string $page): string
    {
        $asked = $request->query('lang');

        return route('madad.pages.sign', ['page' => $page, ...(is_string($asked) && in_array($asked, AnswerWords::LANGUAGES, true) ? ['lang' => $asked] : [])], false);
    }

    /**
     * Where an agreement to sign is made from this page, and whether there is one already; null where nobody can make one.
     *
     * @return array{to: string, isMade: bool}|null
     */
    private function toSign(Request $request, AnswerPage $answer): ?array
    {
        $user = $this->user($request);
        $workspaceId = $this->workspace($user);
        if (count($answer->page->others) !== 1 || ! Route::has('madad.pages.sign') || ! $this->signs->isOn($user, $workspaceId)) {
            return null;
        }
        $maker = AgreementMaker::of($answer->pageId, $workspaceId, $user);

        return $maker === null ? null : ['to' => $this->signAddress($request, $answer->pageId), 'isMade' => $maker->made() !== null];
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }

    private function back(Request $request, AnswerPage $answer, ?string $note): RedirectResponse
    {
        $back = redirect()->to($this->address($request, $answer), 303)->withHeaders(self::PRIVATE);

        return $note === null ? $back : $back->with('madad_answer', [$answer->pageId => $note]);
    }

    /** @param  array<string, string>  $with */
    private function address(Request $request, AnswerPage $answer, array $with = []): string
    {
        $asked = $request->query('lang');

        return route('madad.pages.answer', ['page' => $answer->pageId, ...(is_string($asked) && in_array($asked, AnswerWords::LANGUAGES, true) ? ['lang' => $asked] : []), ...$with], false);
    }

    private function language(Request $request): string
    {
        $asked = $request->query('lang');

        return is_string($asked) && in_array($asked, AnswerWords::LANGUAGES, true) ? $asked : (in_array(app()->getLocale(), AnswerWords::LANGUAGES, true) ? app()->getLocale() : 'en');
    }

    /**
     * The page as it stands now. [$step]: `change` (the owner's own list) or `line` (the line [$which] of it), where the page can
     * still be changed; else what the state of the page says.
     *
     * @param  array<string, mixed>|null  $typed
     */
    private function view(Request $request, AnswerPage $answer, ?CannotAnswer $no = null, string $step = '', ?PageChanges $list = null, string $which = '', ?array $typed = null, int $status = 200): Response
    {
        $page = $answer->page;
        $state = $page->state();
        $language = $this->language($request);
        $asksToChange = $step !== '' || ($request->isMethod('GET') && $request->query('show') === 'change');
        $screen = match (true) {
            $state->isAgreed() => 'agreed',
            $state === State::TakenBack, $state === State::Closed => 'ended',
            $state->isOut() && $asksToChange && $state !== State::Changes => $step === 'line' ? 'line' : 'change',
            $state === State::No => 'no',
            $state === State::Changes => 'changes',
            $state->isOut() => 'waiting',
            self::isNotSentAgain($page) => $step === 'line' ? 'line' : 'change',
            default => throw new NotFoundHttpException,
        };
        $list ??= PageChanges::none($page);
        $marks = in_array($screen, ['change', 'line'], true) ? new PageMarks($list, $page->owner, $language) : null;
        $sheet = $screen === 'line' ? $marks?->sheet($which, $typed) : null;
        $screen = $screen === 'line' && $sheet === null ? 'change' : $screen;
        $asked = in_array($screen, ['changes', 'no'], true) ? $answer->asked($language) : [];
        $isolated = static fn (array $with): array => array_map(static fn (string $value): string => "\u{2068}".$value."\u{2069}", $with);
        $say = static fn (string $key, array $with = []): string => AnswerWords::say($language, AnswerWords::of($page->kind, $key), $isolated($with));
        $people = array_combine($page->others, array_map(static fn (string $person): string => $answer->name($person, $language), $page->others));
        $flash = $request->session()->get('madad_answer', []);
        $recording = $answer->recordingId();

        return response()->view('madad.answer.page', [
            'language' => $language,
            'dir' => AnswerWords::isRightToLeft($language) ? 'rtl' : 'ltr',
            'say' => $say,
            'count' => static fn (string $key, int $count, array $with = []): string => AnswerWords::count($language, $key, $count, $isolated($with)),
            'screen' => $screen,
            // Of the four steps on top. A version that is not sent stands where the page of the signature shows it.
            'at' => match (true) {
                $screen === 'agreed' => 4,
                ! self::isNotSentAgain($page) => 3,
                default => Signatures::has($page, $page->owner) ? 2 : 1,
            },
            'answer' => $answer,
            'page' => $page,
            'people' => $people,
            'asked' => $asked,
            'frames' => $answer->together($asked),
            'chosen' => $no === null ? [] : self::strings($request->post('a')),
            'offers' => $no === null ? [] : self::offers($request),
            // The text in the box is about the wishes they looked at. When somebody asked or took back since then, it could tell one person
            // what another one wanted, so it goes and is written again.
            'note' => $no === null || ! hash_equals($page->standing(), self::text($request, 'seen')) ? '' : mb_substr(mb_scrub(self::text($request, 'note')), 0, AnswerPage::LETTERS * 2),
            'fair' => $screen === 'changes' ? $this->fair($answer, $asked, $language, $no !== null && hash_equals($page->standing(), self::text($request, 'seen'))) : [],
            'look' => new PageLook($page, $page->owner, $language),
            'marks' => $marks,
            // Named once, also when it is about more than one line; the tick is for exactly these.
            'broken' => array_values(array_unique(array_column($no->rules ?? [], 'text'))),
            'known' => implode(',', array_column($no->rules ?? [], 'key')),
            'list' => $list,
            'sheet' => $sheet,
            'seen' => $page->standing(),
            'no' => $no,
            'flash' => is_array($flash) && is_string($flash[$answer->pageId] ?? null) ? $flash[$answer->pageId] : null,
            'when' => $this->clock($request, $language),
            'here' => fn (array $with = []): string => $this->address($request, $answer, $with),
            'sign' => $screen === 'agreed' ? $this->toSign($request, $answer) : null,
            'project' => $answer->project(),
            'back' => ClientResource::getUrl('view', ['record' => $answer->projectId()], panel: 'app'),
            'send' => Route::has('madad.pages.send') ? route('madad.pages.send', ['page' => $answer->pageId], false) : null,
            'paper' => static fn (string $type): ?string => Route::has('madad.pages.file') ? route('madad.pages.file', ['page' => $answer->pageId, 'type' => $type], false) : null,
            'minute' => static fn (int $ms): ?string => $recording === null ? null : CaptureSessionResource::getUrl('view', ['record' => $recording], panel: 'app').'?t='.$ms,
            'recording' => $recording === null ? null : CaptureSessionResource::getUrl('view', ['record' => $recording], panel: 'app'),
        ], $status)->withHeaders(self::PRIVATE + ['Content-Security-Policy' => SecurityHeaders::publicCsp()]);
    }

    /**
     * The fair answer in the language of who asked, with the same in the owner's own when that is another one. With more than one
     * who asked there is none: one text goes to all of them, and each would read what somebody else wanted.
     *
     * @param  list<array<string, mixed>>  $asked
     *                                             `back`: this page answers a press, so an empty box was emptied by them. `days` are the words of a day as the page writes it.
     * @return array{language: string, to: array<string, array<string, string>>, own: array<string, array<string, string>>|null, back: bool, days: array<string, array{weekdays: list<string>, months: list<string>}>}|array{}
     */
    private function fair(AnswerPage $answer, array $asked, string $language, bool $isBack): array
    {
        if ($asked === []) {
            return [];
        }
        $theirs = $answer->languageOf((string) $asked[0]['person']);
        if (count($answer->whoSaid('changes')) > 1) {
            return ['language' => $theirs, 'to' => [], 'own' => null, 'back' => $isBack, 'days' => []];
        }

        $words = PageWords::table();
        $days = static fn (string $lang): array => ['weekdays' => $words['weekdays'][$lang], 'months' => $words['months'][$lang]];

        return ['language' => $theirs, 'to' => $answer->sentences($theirs), 'own' => $theirs === $language ? null : $answer->sentences($language),
            'back' => $isBack, 'days' => [$theirs => $days($theirs), $language => $days($language)]];
    }

    /** A moment as the owner reads it, in their own zone: "Tue 5 Jan, 2:55 PM". */
    private function clock(Request $request, string $language): Closure
    {
        $format = new IntlDateFormatter($language.'@numbers=latn', IntlDateFormatter::NONE, IntlDateFormatter::NONE, new DateTimeZone($this->settings->timezoneFor($this->user($request))), IntlDateFormatter::GREGORIAN,
            $language === 'en' ? 'EEE d MMM, h:mm a' : 'EEE d MMM، h:mm a');

        return static fn (?int $at): string => $at === null ? '' : (string) $format->format($at);
    }

    private static function text(Request $request, string $name): string
    {
        $text = $request->post($name);

        return is_string($text) ? $text : '';
    }

    /**
     * What was typed into the fields of a line, by the names a line has.
     *
     * @return Typed
     */
    private static function fields(mixed $typed): array
    {
        return array_intersect_key(self::strings($typed), array_flip(PageFields::NAMES));
    }

    /** @return array<string, Typed> what was typed for an offer, by the id of the change */
    private static function offers(Request $request): array
    {
        return array_map(self::fields(...), array_filter((array) $request->post('o', []), is_array(...)));
    }

    /** @return array<string, string> */
    private static function strings(mixed $typed): array
    {
        return array_map(static fn (string $one): string => mb_scrub(substr($one, 0, 4 * AnswerPage::LETTERS)), array_filter(is_array($typed) ? $typed : [], is_string(...)));
    }
}
