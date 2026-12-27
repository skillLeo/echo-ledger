<?php

declare(strict_types=1);

namespace App\Http\Controllers\Madad;

use App\Filament\Resources\Clients\ClientResource;
use App\Http\Controllers\Controller;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Client;
use App\Models\User;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageLook;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\Answering\AnswerWords;
use App\Services\Madad\Signing\AgreementMaker;
use App\Services\Madad\Signing\CannotSign;
use App\Services\Madad\Signing\Handwriting;
use App\Services\Madad\Signing\OwnerSigns;
use App\Services\Madad\Signing\Signatures;
use App\Services\Madad\Signing\SignCodes;
use App\Services\Madad\Signing\SignWords;
use App\Services\Madad\Signing\StandardSentences;
use App\Services\Madad\Signing\Wishes;
use App\Services\MailSettings;
use App\Services\SettingsRepository;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\Workspaces;
use DateTimeZone;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use IntlDateFormatter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The agreement to sign, for its owner and nobody else (docs/MADAD_API.md, AG-11). With the id of a page that both said yes to it
 * asks for the names and makes one; with the id of an agreement it shows where that one stands. Opening it saves nothing, and
 * neither does looking at the paper: only the press on "Sign" does. Pictures 58 and 61 of the design.
 */
final class SignPageController extends Controller
{
    private const PRIVATE = ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer'];

    /** What comes back into the form, by the longest it may be. */
    private const FIELDS = ['mail' => 254, 'own' => 600];

    public function __construct(private readonly Workspaces $workspaces, private readonly SettingsRepository $settings, private readonly MailSettings $mail) {}

    public function show(Request $request, string $page): Response|RedirectResponse
    {
        $maker = $this->maker($request, $page);
        if ($maker === null) {
            return $this->standing($request, $this->agreement($request, $page));
        }
        $made = $maker->made();

        return $made === null ? $this->form($request, $maker) : redirect()->to($this->address($request, $made), 303)->withHeaders(self::PRIVATE);
    }

    public function press(Request $request, string $page): Response|RedirectResponse
    {
        $maker = $this->maker($request, $page);
        $agreement = $maker === null ? $this->agreement($request, $page) : null;
        // After that, so nobody else learns from a 403 that this page is there.
        abort_unless(ConsoleAccess::full(), 403);
        $do = self::text($request, 'do');
        try {
            return match (true) {
                $maker !== null => $this->make($request, $maker, $do),
                $do === 'mail' => $this->mailTo($request, $agreement),
                $do === 'sign' => $this->signAgain($request, $agreement),
                $do === 'take_back' => $this->takeBack($request, $agreement),
                default => throw new NotFoundHttpException,
            };
        } catch (CannotSign $no) {
            if ($no->word === 'stop_office') {
                // They said so themselves. Nothing was saved.
                return $this->view($request, $maker !== null ? $maker->projectId() : $agreement->signing->client_id, $maker !== null ? $maker->source : $agreement->page(), 'stop', ['stop' => 'stop_office', ...($agreement !== null ? $this->waysBack($agreement) : [])], null, 200);
            }
            $status = $no->word === 'changed' ? 409 : 422;

            return $maker !== null ? $this->form($request, $maker, $no, $status) : $this->standing($request, $this->agreement($request, $page), $no, $status);
        } catch (Refused) {
            $no = new CannotSign('not_saved');

            return $maker !== null ? $this->form($request, $maker, $no, 422) : $this->standing($request, $this->agreement($request, $page), $no, 422);
        }
    }

    // ---- Presses ------------------------------------------------------------------------------------------------------

    private function make(Request $request, AgreementMaker $maker, string $do): Response|RedirectResponse
    {
        if (($made = $maker->made()) !== null) {
            return redirect()->to($this->address($request, $made), 303)->withHeaders(self::PRIVATE);
        }
        if ($do === 'edit') {
            return $this->form($request, $maker);
        }
        in_array($do, ['read', 'sign'], true) || throw new NotFoundHttpException;
        if (($stop = $this->stop($maker)) !== null) {
            throw new CannotSign($stop);
        }
        $wishes = Wishes::of($request->post(), $maker->source, (string) $maker->owner->email, $this->language($request));
        $draft = $maker->draft($wishes);
        if ($do === 'read') {
            return $this->read($request, $maker, $draft);
        }
        try {
            $id = $maker->sign($wishes, self::text($request, 'seen'), self::hand($request), self::pressOf($request), $request->ip());
        } catch (CannotSign $no) {
            // What is missing now is under the paper and not in the form.
            return in_array($no->word, ['no_office', 'no_mark', 'no_tick', 'changed'], true) ? $this->read($request, $maker, $draft, $no, $no->word === 'changed' ? 409 : 422) : throw $no;
        }

        return redirect()->to($this->address($request, $id), 303)->withHeaders(self::PRIVATE);
    }

    private function signAgain(Request $request, OwnerSigns $agreement): RedirectResponse
    {
        $agreement->sign(self::text($request, 'seen'), self::hand($request), self::pressOf($request), $request->ip());

        return redirect()->to($this->address($request, $agreement->signing->agreement_id), 303)->withHeaders(self::PRIVATE);
    }

    private function mailTo(Request $request, OwnerSigns $agreement): RedirectResponse
    {
        in_array($agreement->page()->state(), [State::Closed, State::TakenBack, State::Signed], true) && throw new CannotSign('changed');
        $agreement->codeGoesTo(Wishes::mail($request->post('mail'), (string) $this->user($request)->email));

        return redirect()->to($this->address($request, $agreement->signing->agreement_id), 303)->withHeaders(self::PRIVATE)->with('madad_sign', [$agreement->signing->agreement_id => 'saved']);
    }

    /** Then the page is there that it was made from, to make a new one. */
    private function takeBack(Request $request, OwnerSigns $agreement): RedirectResponse
    {
        $agreement->takeBack(self::text($request, 'seen'));

        return redirect()->to($this->address($request, $agreement->signing->source_id), 303)->withHeaders(self::PRIVATE)->with('madad_sign', [$agreement->signing->source_id => 'taken_back']);
    }

    /**
     * What its owner can still do with a version that is not sent: take the agreement back, and change it when the other person has
     * one already. After it was sent that stands on the page of the answer.
     *
     * @return array{standing: string|null, change: string|null}
     */
    private function waysBack(OwnerSigns $agreement): array
    {
        $page = $agreement->page();
        $isHere = $page->state() === State::Draft && Signatures::areWhole($page);

        return ['standing' => $isHere ? $page->standing() : null,
            'change' => $isHere && $page->wasSent() && Route::has('madad.pages.answer') ? route('madad.pages.answer', ['page' => $agreement->signing->agreement_id, 'show' => 'change'], false) : null];
    }

    /** @return array<string, string> what this session was told about the page [$id] */
    private static function flash(Request $request, string $id): array
    {
        $flash = $request->session()->get('madad_sign', []);

        return is_array($flash) && is_string($flash[$id] ?? null) ? ['flash' => $flash[$id]] : [];
    }

    /**
     * First what only they know: whether this belongs to an official office. No list of words can say it, so nothing is signed before
     * they answered, and a yes ends it. Then the tick: without it nothing was signed, whatever stands in the field.
     */
    private static function hand(Request $request): Handwriting
    {
        match (self::text($request, 'office')) {
            'no' => null,
            'yes' => throw new CannotSign('stop_office'),
            default => throw new CannotSign('no_office', 'office'),
        };
        $request->boolean('tick') || throw new CannotSign('no_tick', 'tick');

        return (self::text($request, 'way') === 'draw' ? Handwriting::drawn(self::text($request, 'drawn')) : Handwriting::typed(self::text($request, 'letters'))) ?? throw new CannotSign('no_mark', 'letters');
    }

    private static function pressOf(Request $request): string
    {
        $form = self::text($request, 'form');

        return preg_match('/\A[A-Za-z0-9]{32}\z/', $form) === 1 ? $form : throw new CannotSign('not_saved');
    }

    // ---- What is shown ------------------------------------------------------------------------------------------------

    /** The names, the address for the code and the sentences; or why nobody can make an agreement from this page. */
    private function form(Request $request, AgreementMaker $maker, ?CannotSign $no = null, int $status = 200): Response
    {
        $language = $this->language($request);
        $stop = $this->stop($maker);
        $isSent = $request->isMethod('POST');
        $people = [];
        foreach ([$maker->source->owner, ...$maker->source->others] as $person) {
            $people[$person] = ['is_owner' => $person === $maker->source->owner, 'called' => self::name($maker->source, $person, $language)];
            foreach (['name', 'company', 'city'] as $field) {
                $people[$person][$field] = $isSent ? mb_substr(mb_scrub(self::typed($request, $person, $field)), 0, 200) : '';
            }
        }

        return $this->view($request, $maker->projectId(), $maker->source, $stop === null ? 'form' : 'stop', [
            ...self::flash($request, $maker->pageId),
            'stop' => $stop,
            'people' => $people,
            'typed' => array_map(static fn (int $most, string $name): string => mb_substr(mb_scrub(self::text($request, $name)), 0, $most), self::FIELDS, array_keys(self::FIELDS)),
            'sentences' => array_map(static fn (array $one): string => $one['text'][$language] ?? $one['text']['en'], StandardSentences::all()),
            // On when it is opened. After that as they set it.
            'on' => $isSent ? array_filter((array) $request->post('std', []), is_string(...)) : array_keys(StandardSentences::all()),
            'needsLawyer' => StandardSentences::needALawyer(),
            'leftOpen' => array_map(static fn (array $line): string => $line['text'][$language] ?? $line['label'][$language] ?? array_values($line['text'] ?? $line['label'])[0], $maker->leftOpen()),
        ], $no, $status);
    }

    /** The whole paper, with where each line comes from, and the field to sign in. Everything typed before goes with it. */
    private function read(Request $request, AgreementMaker $maker, Page $draft, ?CannotSign $no = null, int $status = 200): Response
    {
        return $this->view($request, $maker->projectId(), $draft, 'read', ['tags' => $maker->tags($draft), 'kept' => self::kept($request, $maker->source), 'needsLawyer' => StandardSentences::needALawyer(), 'isAgain' => false, 'wasInCall' => $maker->wasSaidInCall()], $no, $status);
    }

    private function standing(Request $request, OwnerSigns $agreement, ?CannotSign $no = null, int $status = 200): Response
    {
        $page = $agreement->page();
        $state = $page->state();
        $screen = match (true) {
            in_array($state, [State::Closed, State::TakenBack], true) => 'ended',
            ! Signatures::areWhole($page) => 'broken',
            $state === State::Signed => 'signed',
            OwnerSigns::isWanted($page) => 'read',
            default => 'waiting',
        };

        return $this->view($request, $agreement->signing->client_id, $page, $screen, [
            ...self::flash($request, $agreement->signing->agreement_id),
            ...$this->waysBack($agreement),
            // Where a line comes from helps before the signature. What both signed is one text.
            'tags' => $screen === 'signed' ? [] : $agreement->tags($page),
            'otherName' => $screen === 'signed' ? self::otherName($page, $agreement) : null,
            'kept' => [],
            'isAgain' => $page->version() > 1,
            'wasInCall' => false,
            'needsLawyer' => $screen === 'read' && StandardSentences::needALawyer(),
            'signatures' => in_array($screen, ['signed', 'waiting'], true) ? Signatures::of($page) : [],
            'codeTo' => SignCodes::covered($agreement->signing->mail),
            'isOut' => $state->isOut(),
            'hasAnswer' => in_array($state, [State::Changes, State::No], true),
            'saidNo' => $state === State::No,
            'lastAt' => array_last($page->events())['at'] ?? null,
            'happened' => $this->happened($page, $this->language($request)),
            'paper' => static fn (string $type): ?string => Route::has('madad.pages.file') ? route('madad.pages.file', ['page' => $agreement->signing->agreement_id, 'type' => $type], false) : null,
            'source' => $this->address($request, $agreement->signing->source_id),
            'send' => Route::has('madad.pages.send') ? route('madad.pages.send', ['page' => $agreement->signing->agreement_id], false) : null,
            'answer' => Route::has('madad.pages.answer') ? route('madad.pages.answer', ['page' => $agreement->signing->agreement_id], false) : null,
        ], $no, $status);
    }

    /**
     * The name that the other person signed with, when it is another one than in the agreement. They may write it in other letters, so
     * nothing is refused: its owner is told both.
     *
     * @return array{name: string, there: string}|null
     */
    private static function otherName(Page $page, OwnerSigns $agreement): ?array
    {
        $plain = static fn (string $name): string => mb_strtolower((string) preg_replace('/[^\p{L}\p{N}]+/u', '', $name));
        $signed = Signatures::of($page)[$page->others[0]]->name ?? '';
        $there = $agreement->nameOf($page->others[0]);

        return $plain($signed) === $plain($there) ? null : ['name' => $signed, 'there' => $there];
    }

    /** @return list<array{says: string, at: int, good: bool}> every press on it in its order, with the words of the owner's side of a page */
    private function happened(Page $page, string $language): array
    {
        $all = [];
        foreach ($page->events() as $event) {
            $with = ['person' => self::name($page, $event['who'], $language), 'version' => (string) $event['version']];
            $with = array_map(static fn (string $value): string => "\u{2068}".$value."\u{2069}", $with);
            $key = match ($event['what']) {
                'sent' => 'did_sent',
                'signed' => $event['who'] === $page->owner ? 'did_you_signed' : 'did_signed',
                'changes' => 'did_changes',
                'no' => 'did_no',
                'answer taken back' => 'did_back',
                'page taken back' => 'did_take_back',
                'closed' => 'did_close',
                default => null,
            };
            if ($key !== null) {
                $all[] = ['says' => AnswerWords::say($language, AnswerWords::of($page->kind, $key), $with), 'at' => $event['at'], 'good' => $event['what'] === 'signed'];
            }
        }

        return $all;
    }

    /** @param  array<string, mixed>  $with */
    private function view(Request $request, string $projectId, Page $page, string $screen, array $with, ?CannotSign $no, int $status): Response
    {
        $language = $this->language($request);
        $clock = new IntlDateFormatter($language.'@numbers=latn', IntlDateFormatter::NONE, IntlDateFormatter::NONE, new DateTimeZone($this->settings->timezoneFor($this->user($request))), IntlDateFormatter::GREGORIAN, $language === 'en' ? 'EEE d MMM, h:mm a' : 'EEE d MMM، h:mm a');

        return response()->view('madad.sign.page', [
            'flash' => null, 'tags' => [], 'standing' => null, 'change' => null, ...$with,
            'language' => $language,
            'dir' => SignWords::isRightToLeft($language) ? 'rtl' : 'ltr',
            'say' => static fn (string $key, array $with = []): string => SignWords::say($language, $key, array_map(static fn (string $value): string => "\u{2068}".$value."\u{2069}", $with)),
            'screen' => $screen,
            'page' => $page,
            'look' => new PageLook($page, $page->owner, $language),
            'soundsLike' => $screen === 'read' ? AgreementMaker::soundsLikeAnOffice($page->body(), $language) : null,
            // What they chose stays when something else is missing. When the text changed since, it was chosen for another one.
            'office' => $no !== null && $no->word !== 'changed' && self::text($request, 'office') === 'no' ? 'no' : '',
            'isTicked' => $no !== null && $no->word !== 'changed' && $request->boolean('tick'),
            'other' => self::name($page, $page->others[0], $language),
            'called' => static fn (string $person): string => self::name($page, $person, $language),
            'seen' => $page->fingerprint(),
            'form' => Str::random(32),
            'drawn' => $request->isMethod('POST') && Handwriting::drawn(self::text($request, 'drawn')) !== null ? self::text($request, 'drawn') : '',
            'letters' => $request->isMethod('POST') ? mb_substr(mb_scrub(self::text($request, 'letters')), 0, Handwriting::MOST_LETTERS) : '',
            'no' => $no,
            'when' => static fn (?int $at): string => $at === null ? '' : (string) $clock->format($at),
            'project' => Client::query()->whereKey($projectId)->value('name'),
            'back' => ClientResource::getUrl('view', ['record' => $projectId], panel: 'app'),
            'here' => $request->getPathInfo().(is_string($request->query('lang')) ? '?lang='.$language : ''),
        ], $status)->withHeaders(self::PRIVATE + ['Content-Security-Policy' => SecurityHeaders::publicCsp()]);
    }

    /** @return array<string, string> the fields of the form by their names, to go with the paper */
    private static function kept(Request $request, Page $source): array
    {
        $kept = array_combine(array_keys(self::FIELDS), array_map(static fn (string $name): string => self::text($request, $name), array_keys(self::FIELDS)));
        foreach ([$source->owner, ...$source->others] as $person) {
            foreach (['name', 'company', 'city'] as $field) {
                $kept["p[{$person}][{$field}]"] = self::typed($request, $person, $field);
            }
        }
        foreach (array_values(array_filter((array) $request->post('std', []), is_string(...))) as $n => $id) {
            $kept["std[{$n}]"] = $id;
        }

        return $kept;
    }

    // ---- Who asks -----------------------------------------------------------------------------------------------------

    private function stop(AgreementMaker $maker): ?string
    {
        return $maker->stop() ?? ($this->mail->delivers() ? null : 'stop_mail');
    }

    private function maker(Request $request, string $page): ?AgreementMaker
    {
        return AgreementMaker::of($page, $this->workspace($request), $this->user($request));
    }

    private function agreement(Request $request, string $page): OwnerSigns
    {
        return OwnerSigns::of($page, $this->workspace($request), $this->user($request)) ?? throw new NotFoundHttpException;
    }

    private function workspace(Request $request): int
    {
        return (int) ($this->workspaces->current($this->user($request))->id ?? throw new NotFoundHttpException);
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }

    private function address(Request $request, string $page): string
    {
        $asked = $request->query('lang');

        return route('madad.pages.sign', ['page' => $page, ...(is_string($asked) && in_array($asked, SignWords::LANGUAGES, true) ? ['lang' => $asked] : [])], false);
    }

    private function language(Request $request): string
    {
        $asked = $request->query('lang');

        return is_string($asked) && in_array($asked, SignWords::LANGUAGES, true) ? $asked : (in_array(app()->getLocale(), SignWords::LANGUAGES, true) ? app()->getLocale() : 'en');
    }

    private static function name(Page $page, string $person, string $language): string
    {
        $name = array_column($page->body()['people'], 'name', 'id')[$person] ?? [];

        return $name[$language] ?? $name['en'] ?? array_values($name)[0] ?? '';
    }

    /** What was typed for [$person]; nothing for a form that came without it. */
    private static function typed(Request $request, string $person, string $field): string
    {
        $people = $request->post('p');
        $one = is_array($people) ? $people[$person] ?? null : null;
        $typed = is_array($one) ? $one[$field] ?? null : null;

        return is_string($typed) ? $typed : '';
    }

    private static function text(Request $request, string $name): string
    {
        $text = $request->post($name);

        return is_string($text) ? $text : '';
    }
}
