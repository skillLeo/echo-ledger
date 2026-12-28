<?php

declare(strict_types=1);

namespace App\Http\Controllers\Madad;

use App\Filament\Resources\CaptureSessions\CaptureSessionResource;
use App\Http\Controllers\Controller;
use App\Http\Middleware\InWindow;
use App\Http\Middleware\OwnWindow;
use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Madad\Agreed\Draft\PrivateSubject;
use App\Services\Madad\Agreed\Draft\Problem;
use App\Services\Madad\Agreed\Draft\WhatNow;
use App\Services\Madad\Agreed\PageFields;
use App\Services\Madad\Agreed\PageMoney;
use App\Services\Madad\Agreed\PageWords;
use App\Services\Madad\Checking\CannotCheck;
use App\Services\Madad\Checking\CheckPage;
use App\Services\Madad\Checking\CheckSheet;
use App\Services\Madad\Checking\CheckWords;
use App\Services\Madad\Checking\HeardSoFar;
use App\Services\Madad\Reading\ReadForFacts;
use App\Services\SettingsRepository;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\Workspaces;
use Closure;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use IntlDateFormatter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "What now?" and "Check" of a page after a call (docs/MADAD_API.md, AG-05), for the person whose call it is and for nobody else.
 * Opening them changes nothing. Each POST is one press, saved before it is answered (Checking\CheckPage). Nothing is sent from
 * here: "Next" makes the page for its owner alone and leads to "Send".
 */
final class CheckPageController extends Controller
{
    private const PRIVATE = ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer'];

    public function __construct(private readonly Workspaces $workspaces, private readonly SettingsRepository $settings) {}

    public function now(Request $request, string $session): Response
    {
        return $this->whatNow($request, $this->page($request, $session));
    }

    /** The owner wants the page: it is made, or made again when it failed. Which voice is theirs can come along. */
    public function want(Request $request, ReadForFacts $reading, string $session): RedirectResponse|Response|JsonResponse
    {
        $check = $this->pageToPress($request, $session);
        $voice = $request->post('voice');
        is_string($voice) && $voice !== '' ? $reading->iAm($check->call, $voice) : null;
        if (! $check->want($this->language($request))) {
            return $this->refused($request, $no = new CannotCheck('cannot_make')) ?? $this->whatNow($request, $check, $no);
        }

        return $this->done($request, $this->address($request, $check, 'calls.page'));
    }

    public function check(Request $request, string $session): RedirectResponse|Response
    {
        $check = $this->page($request, $session);

        return $check->draft === null || ($check->draft['page'] === null && ! $check->hasLines()) || $check->draft['state'] === 'waiting' ? redirect()->to($this->address($request, $check, 'calls.page'))->withHeaders(self::PRIVATE) : $this->sheet($request, $check);
    }

    public function change(Request $request, string $session): RedirectResponse|Response|JsonResponse
    {
        $check = $this->pageToPress($request, $session);
        $text = static fn (string $name): string => is_string($request->post($name)) ? $request->post($name) : '';
        try {
            $check->press($text('do'), $text('id'), (array) $request->post());
        } catch (CannotCheck $no) {
            return $this->refused($request, $no) ?? $this->sheet($request, $check, $no);
        }

        return $text('do') === 'typed' ? response()->noContent()->withHeaders(self::PRIVATE) : $this->done($request, $this->address($request, $check, 'calls.page.check', $text('id')));
    }

    public function next(Request $request, string $session): RedirectResponse|Response|JsonResponse
    {
        $check = $this->pageToPress($request, $session);
        try {
            $id = $check->next(is_string($request->post('seen')) ? $request->post('seen') : '');
        } catch (CannotCheck $no) {
            return $this->refused($request, $no) ?? $this->sheet($request, $check, $no);
        }

        return $this->done($request, $this->send($request, $id));
    }

    // ---- Who may ------------------------------------------------------------------------------------------------------

    /** The same for a press. Whoever may only look at the workspace changes nothing; a call that is not theirs is there for nobody. */
    private function pageToPress(Request $request, string $session): CheckPage
    {
        $check = $this->page($request, $session);
        abort_unless(ConsoleAccess::full(), 403);

        return $check;
    }

    private function page(Request $request, string $session): CheckPage
    {
        $user = $this->user($request);

        return CheckPage::of($session, $user, (int) ($this->workspaces->current($user)->id ?? throw new NotFoundHttpException)) ?? throw new NotFoundHttpException;
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }

    // ---- Where to -----------------------------------------------------------------------------------------------------

    /** The page of "Send" (AG-06), by its address: in the language they read here, and as a copy when that was chosen. */
    private function send(Request $request, string $pageId): string
    {
        $with = http_build_query(array_diff_key($this->kept($request), ['see' => 0]));

        return (InWindow::call($request) === null ? '/madad' : OwnWindow::PATH).'/pages/'.$pageId.'/send'.($with === '' ? '' : '?'.$with);
    }

    /** The language of the owner: the one the address asks for, as "Send" does, because an account has no Arabic yet; else that of the account. */
    private function language(Request $request): string
    {
        $asked = $request->query('lang');

        return is_string($asked) && in_array($asked, CheckWords::LANGUAGES, true) ? $asked : CheckWords::language(app()->getLocale());
    }

    /** @return array<string, string> what the address keeps: the two languages, and that only a copy is wanted */
    private function kept(Request $request): array
    {
        return array_filter(['lang' => $request->query('lang'), 'see' => $request->query('see'), 'how' => $request->query('how') === 'pdf' ? 'pdf' : null], static fn (mixed $is): bool => is_string($is) && preg_match('/^[a-z]{2,3}$/D', $is) === 1);
    }

    private function address(Request $request, CheckPage $check, string $route, string $line = ''): string
    {
        return route(InWindow::route($request, $route), ['session' => $check->call->id, ...$this->kept($request)], false).(preg_match('/^[la][0-9a-f]{16}$/D', $line) === 1 ? '#line-'.$line : '');
    }

    /** A press that is saved: on to the page that shows it. A script gets its address as `open`, as "Send" gives it. */
    private function done(Request $request, string $address): RedirectResponse|JsonResponse
    {
        return $request->expectsJson() ? response()->json(['open' => $address], 200, self::PRIVATE) : redirect()->to($address, 303)->withHeaders(self::PRIVATE);
    }

    /** A press that changed nothing, for a script; null: the page itself says it. */
    private function refused(Request $request, CannotCheck $no): ?JsonResponse
    {
        return $request->expectsJson() ? response()->json(['message' => CheckWords::say($this->language($request), $no->word), 'code' => $no->word, 'field' => $no->field], $no->status, self::PRIVATE) : null;
    }

    // ---- What is shown ------------------------------------------------------------------------------------------------

    private function whatNow(Request $request, CheckPage $check, ?CannotCheck $no = null): Response
    {
        $state = match (true) {
            $check->draft === null => 'none',
            $check->draft['state'] === 'waiting' && $check->draft['reason'] === 'who' => 'who',
            default => $check->draft['state'],
        };

        $month = $check->month();
        // Nothing was made because none was left, and now there are pages again: it begins as if nobody had asked.
        $state = $state === 'failed' && $check->draft['reason'] === 'month' && ! $month['is_full'] && ! $check->hasLines() ? 'none' : $state;
        // What the words of the call say today, over what was written down with the page: they can have been corrected since. The draft
        // keeps its own answer, because "look" makes every line a question also when the owner sends a summary of a private call.
        // While they are written down again nobody knows, and no way is marked.
        $now = ! in_array($state, ['ready', 'failed'], true) ? ['', ''] : match (PrivateSubject::isIn($check->call)) {
            true => WhatNow::PRIVATE_SUBJECT,
            null => ['', ''],
            false => $check->draft['page']['now'] ?? ['', ''],
        };

        return $this->show('now', $request, $check, $no, [
            'state' => $state,
            'month' => $month,
            // Only where a page would have to be made: one that is there goes on.
            'notes' => $month['is_full'] && ($state === 'none' || ($state === 'failed' && ! $check->hasLines())) ? HeardSoFar::notes($check) : null,
            'reason' => $check->draft['reason'] ?? null,
            'now' => $now,
            'heard' => $state === 'waiting' ? HeardSoFar::of($check) : null,
            // In the language of the owner, as far as the page has it: this side is only for them.
            'sheet' => in_array($state, ['ready', 'failed'], true) && $check->hasLines() ? new CheckSheet($check, in_array($this->language($request), $check->languages(), true) ? $this->language($request) : $check->languages()[0]) : null,
            'old' => $check->isSent() ? null : $check->oldPoint(),
            'sound' => $this->sound($request, $check),
            'voices' => $state === 'who' ? HeardSoFar::voices($check->call) : [],
        ]);
    }

    private function sheet(Request $request, CheckPage $check, ?CannotCheck $no = null): Response
    {
        $languages = $check->languages();
        $asked = $request->query('see');
        // The page as the other person will see it: in their language, when there are two.
        $see = is_string($asked) && in_array($asked, $languages, true) ? $asked : $languages[count($languages) - 1];
        $half = $check->isSent() ? null : $check->half();
        $of = static fn (mixed $id): string => is_string($id) ? $id : '';
        $edit = $request->isMethod('POST') ? ($request->post('do') === 'edit' ? $of($request->post('id')) : '') : ($of($request->query('edit')) ?: ($request->query->has('add') ? '' : $of($half['what'] ?? '')));
        $add = $request->isMethod('POST') ? ($request->post('do') === 'add' ? ($of($request->post('id')) ?: 'new') : '') : ($of($request->query('add')) ?: ($request->query->has('edit') ? '' : $of($half['what'] ?? '')));
        $isLine = array_any($check->lines(), static fn (array $line): bool => $line['id'] === $edit && ! $line['out']);
        $edit = $isLine && ! $check->isSent() ? $edit : '';
        $add = $edit === '' && ! $check->isSent() && $add !== '' && ($add === 'new' || str_starts_with($add, 'not_said:') || array_any($check->leftOut(), static fn (array $row): bool => $row['id'] === $add && $row['words'] !== null)) ? $add : '';
        $typed = $no !== null ? (array) $request->post() : (($half['what'] ?? null) === ($edit ?: $add) ? $half['typed'] : []);
        $question = $check->isSent() ? null : $check->question();

        return $this->show('check', $request, $check, $no, [
            'sheet' => new CheckSheet($check, $see),
            'see' => $see,
            'question' => $question,
            'old' => $question === null ? $check->oldPoint() : null,
            'edit' => $edit,
            'add' => $add,
            'typed' => $typed,
            'units' => array_map(static fn (string|array $name): string => is_array($name) ? $name['other'] : $name, PageWords::table()['money'][$this->language($request)]),
            'amount' => static fn (int $coins, string $unit): string => PageMoney::isUnit($unit) ? PageFields::amount($coins, $unit) : '',
            'seen' => $check->isSent() ? null : $check->page()?->fingerprint(),
            'asks' => static fn (string $ask, string $language): string => Problem::tryFrom($ask)?->words()[$language] ?? CheckWords::say($language, in_array($ask, [CheckPage::LOOK, CheckPage::CHANGED, CheckPage::BROKEN], true) ? 'ask_'.$ask : 'ask_look'),
            'sound' => $this->sound($request, $check),
        ]);
    }

    /** The recording, for the minute beside a line; null when there is nothing to hear any more. */
    private function sound(Request $request, CheckPage $check): ?string
    {
        $primary = $check->call->primaryRecording;

        return $primary?->isReady() === true && $check->call->audio_deleted_at === null ? (InWindow::call($request) === null ? route('admin.recordings.stream', ['recording' => $primary->id], false) : route('madad.window.calls.page.sound', ['session' => $check->call->id], false)) : null;
    }

    /** @param  array<string, mixed>  $with */
    private function show(string $view, Request $request, CheckPage $check, ?CannotCheck $no, array $with): Response
    {
        $language = $this->language($request);
        $kept = $this->kept($request);
        $inWindow = InWindow::call($request) !== null;

        return response()->view('madad.check.'.$view, [
            'language' => $language,
            'dir' => CheckWords::isRightToLeft($language) ? 'rtl' : 'ltr',
            'say' => static fn (string $key, array $names = []): string => CheckWords::say($language, $key, array_map(static fn (string|int $name): string => is_int($name) ? (string) $name : "\u{2068}{$name}\u{2069}", $names)),
            'check' => $check,
            'them' => $check->them(),
            'canPress' => ConsoleAccess::full(),
            'project' => $check->file->name,
            // In a window of the app the call stands behind it already, and nothing leads out of it.
            'inWindow' => $inWindow,
            'recording' => $inWindow ? OwnWindow::CLOSED : CaptureSessionResource::getUrl('view', ['record' => $check->call->id], panel: 'app'),
            'here' => static fn (string $route, array $more = []): string => route(InWindow::route($request, 'calls.page'.$route), ['session' => $check->call->id, ...array_diff_key($kept, $more), ...array_filter($more, static fn (mixed $is): bool => $is !== null)], false),
            'send' => $check->pageId() === null ? null : $this->send($request, $check->pageId()),
            'clock' => ClientWorkspace::clock(...),
            // An earlier call, at the moment that is quoted: what is said about it can be heard. A window has only its own call.
            'moment' => $inWindow ? null : static fn (string $call, int $ms): string => CaptureSessionResource::getUrl('view', ['record' => $call], panel: 'app').'?t='.$ms,
            'day' => $this->day($request, $language),
            'no' => $no,
            ...$with,
        ], $no === null ? 200 : 422)->withHeaders(self::PRIVATE + ['Content-Security-Policy' => SecurityHeaders::publicCsp()]);
    }

    /** A day of an earlier call as its owner reads it: "Tue 8 Dec". */
    private function day(Request $request, string $language): Closure
    {
        $format = new IntlDateFormatter($language.'@numbers=latn', IntlDateFormatter::NONE, IntlDateFormatter::NONE, new DateTimeZone($this->settings->timezoneFor($this->user($request))), IntlDateFormatter::GREGORIAN, 'EEE d MMM');

        return static fn (?\DateTimeInterface $at): string => $at === null ? '' : (string) $format->format($at);
    }
}
