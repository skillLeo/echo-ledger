<?php

declare(strict_types=1);

namespace App\Http\Controllers\Madad;

use App\Filament\Resources\Clients\ClientResource;
use App\Http\Controllers\Controller;
use App\Http\Middleware\InWindow;
use App\Http\Middleware\SecurityHeaders;
use App\Models\Client;
use App\Models\User;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\State;
use App\Services\Madad\Papers\AgreedPapers;
use App\Services\Madad\Papers\PaperPdf;
use App\Services\Madad\Papers\PaperText;
use App\Services\Madad\Papers\PaperWord;
use App\Services\Madad\Sending\CannotSend;
use App\Services\Madad\Sending\FirstName;
use App\Services\Madad\Sending\How;
use App\Services\Madad\Sending\Order;
use App\Services\Madad\Sending\Preview;
use App\Services\Madad\Sending\SendPage;
use App\Services\Madad\Sending\SendWords;
use App\Services\Madad\Signing\OwnerSigns;
use App\Services\Madad\Signing\Signatures;
use App\Services\MailSettings;
use App\Services\SettingsRepository;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\Workspaces;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use IntlDateFormatter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Send" of a page after a call (docs/MADAD_API.md, AG-06), for the person whose page it is and for nobody else. It opens with the
 * id of a page that "Check" has made. Opening it changes nothing and sends nothing; each POST is one press of the owner, to one
 * person (Sending\SendPage).
 */
final class SendPageController extends Controller
{
    private const PRIVATE = ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer'];

    /** Where a press on "Open WhatsApp" goes on its way: wa.me, and what it leads to. */
    private const WHATSAPP = 'https://wa.me https://api.whatsapp.com https://web.whatsapp.com';

    public function __construct(private readonly Workspaces $workspaces, private readonly SettingsRepository $settings, private readonly MailSettings $mail) {}

    public function show(Request $request, string $page): Response|RedirectResponse
    {
        $send = $this->sendPage($request, $page);
        // An agreement that its owner has not signed yet, that both signed, or with a broken signature: there is nothing to send of it.
        $isToSign = $send->page->kind === Kind::Agreement && ($send->page->state()->isAgreed() || OwnerSigns::isWanted($send->page) || ! Signatures::areWhole($send->page));

        // Signing has its own page, which no window of the app has.
        abort_if($isToSign && InWindow::call($request) !== null, 404);

        return $isToSign && Route::has('madad.pages.sign') ? redirect()->to(route('madad.pages.sign', ['page' => $send->pageId, ...(is_string($request->query('lang')) ? ['lang' => $request->query('lang')] : [])], false), 303)->withHeaders(self::PRIVATE) : $this->view($request, $send);
    }

    /** One press: to WhatsApp, or back to the page, which says what was done. A script gets the address for WhatsApp as `open`. */
    public function send(Request $request, string $page): RedirectResponse|Response|JsonResponse
    {
        $send = $this->sendPageToPress($request, $page);
        $text = fn (string $name): string => is_string($request->post($name)) ? $request->post($name) : '';
        $to = $text('to');
        $of = fn (string $name): string => is_array($request->post($name)) && is_string($request->post($name)[$to] ?? null) ? $request->post($name)[$to] : '';
        $how = How::tryFrom($text('how')) ?? throw new NotFoundHttpException;
        $answers = array_values(array_unique(array_filter((array) $request->post('answers', []), is_string(...))));
        $message = $text('message');
        try {
            $address = $send->send(new Order(how: $how, to: $to, answers: $answers, seen: $text('seen'), press: substr($text('press'), 0, 64),
                language: in_array($text('language'), $send->languages(), true) ? $text('language') : $send->languages()[0], message: $message,
                phone: $of('phone'), email: $of('email'), last4: $of('last4'), locks: $request->has('has_lock') ? $request->boolean('locks') : null, isReminder: $request->boolean('reminder')));
        } catch (CannotSend $no) {
            if ($request->expectsJson()) {
                return response()->json(['message' => SendWords::say($this->language($request), $no->word, ['person' => $send->name($to, $this->language($request))]), 'code' => $no->word, 'field' => $no->field], 422, self::PRIVATE);
            }

            return $this->view($request, $this->sendPage($request, $page), $no, $to);
        }
        if ($request->expectsJson()) {
            return response()->json(['open' => $address], 200, self::PRIVATE);
        }
        if ($address !== null) {
            return redirect()->away($address, 303)->withHeaders(self::PRIVATE);
        }

        // What they wrote goes with the link when they share it.
        return redirect()->to($this->address($request, $send), 303)->withHeaders(self::PRIVATE)->with('madad_shares', $how === How::Link && trim($message) !== '' ? [$to => Str::limit(trim($message), SendPage::LETTERS, '')] : []);
    }

    /** "Yes, I did": the owner says that they pressed Send in WhatsApp. */
    public function pressed(Request $request, string $page): RedirectResponse|JsonResponse
    {
        $send = $this->sendPageToPress($request, $page);
        $send->pressedInWhatsApp(is_string($request->post('to')) ? $request->post('to') : '');

        return $request->expectsJson() ? response()->json(['open' => null], 200, self::PRIVATE) : redirect()->to($this->address($request, $send), 303)->withHeaders(self::PRIVATE);
    }

    /** The page as a file for its owner. The PDF of an agreed page is the one that is kept, where it is made already. */
    public function file(Request $request, AgreedPapers $papers, string $page, string $type): Response
    {
        $send = $this->sendPage($request, $page);
        $userId = (int) $this->user($request)->id;
        $kept = $type === 'pdf' && PaperText::isAgreed($send->page) ? $papers->find($page, $send->page->version(), $send->projectId(), $userId, $send->page->kind)?->file : null;
        if ($kept === null && $type === 'pdf' && $send->page->kind === Kind::Agreement) {
            // The owner gets the file that is kept and can be checked, also when nobody asked for it yet. Null: it is not signed.
            $kept = $papers->make($page, $send->projectId(), (int) $this->workspaces->current($this->user($request))?->id, $userId)?->file;
        }
        $make = fn (): PaperText => PaperText::of($send->page, AgreedPapers::zone($userId));
        $bytes = $kept ?? ($type === 'pdf' ? PaperPdf::make($make()) : PaperWord::make($make()));

        return response($bytes, 200, self::PRIVATE + ['Content-Type' => $type === 'pdf' ? 'application/pdf' : 'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'Content-Length' => (string) strlen($bytes), 'X-Content-Type-Options' => 'nosniff', 'Content-Disposition' => 'attachment; filename="'.PaperText::fileName($send->page, $type === 'pdf' ? 'pdf' : 'docx').'"']);
    }

    /** The same for a press. Whoever may only look at the workspace sends nothing; a page that is not theirs is not there for anybody. */
    private function sendPageToPress(Request $request, string $page): SendPage
    {
        $send = $this->sendPage($request, $page);
        abort_unless(ConsoleAccess::full(), 403);

        return $send;
    }

    private function sendPage(Request $request, string $page): SendPage
    {
        $user = $this->user($request);

        return SendPage::of($page, (int) ($this->workspaces->current($user)->id ?? throw new NotFoundHttpException), $user) ?? throw new NotFoundHttpException;
    }

    private function user(Request $request): User
    {
        /** @var User */
        return $request->user();
    }

    private function language(Request $request): string
    {
        $asked = $request->query('lang');

        return is_string($asked) && in_array($asked, SendWords::LANGUAGES, true) ? $asked : (in_array(app()->getLocale(), SendWords::LANGUAGES, true) ? app()->getLocale() : 'en');
    }

    /** @param  array<string, string>  $with */
    private function address(Request $request, SendPage $send, array $with = []): string
    {
        $asked = $request->query('lang');

        return route(InWindow::route($request, 'pages.send'), ['page' => $send->pageId, ...(is_string($asked) && in_array($asked, SendWords::LANGUAGES, true) ? ['lang' => $asked] : []), ...$with], false);
    }

    /** @param  string  $to  who the press was for that was refused */
    private function view(Request $request, SendPage $send, ?CannotSend $no = null, string $to = ''): Response
    {
        $language = $this->language($request);
        $people = $send->people($language);
        $state = $send->page->state();
        $answering = array_values(array_filter($people, static fn (array $one): bool => $one['answers']));
        $isRefusedReminder = $no !== null && $request->boolean('reminder');
        $step = match (true) {
            $state->isAgreed() => 'over',
            $state === State::TakenBack, $state === State::Closed => 'ended',
            $send->isLate() => 'late',
            $state->isOut() && ! $isRefusedReminder && ($no !== null || $request->query->has('again')) => 'send',
            $state->isOut() => 'waiting',
            default => 'send',
        };
        $languages = $send->languages();
        $asked = $request->input('language');
        // The other person's language: the one of their link or in the project's contacts, else the one of the page that is not the owner's.
        $chosen = is_string($asked) && in_array($asked, $languages, true) ? $asked
            : (collect($answering)->map(static fn (array $one): ?string => $one['language'])->first(static fn (?string $one): bool => in_array($one, $languages, true))
                ?? collect($languages)->first(static fn (string $one): bool => $one !== $language) ?? $languages[0]);
        $how = How::tryFrom(is_string($request->input('how')) ? $request->input('how') : '') ?? How::WhatsApp;
        // One person alone: the owner came for them, or the press for them was refused after the others had theirs.
        $only = $no === null ? $request->query('again') : $to;
        $call = InWindow::call($request);

        return response()->view('madad.send.page', [
            'language' => $language,
            'dir' => SendWords::isRightToLeft($language) ? 'rtl' : 'ltr',
            'say' => static fn (string $key, array $with = []): string => SendWords::say($language, SendWords::of($send->page->kind, $key), array_map(static fn (string $value): string => "\u{2068}".$value."\u{2069}", $with)),
            'in' => static fn (string $to, string $key, array $with = []): string => SendWords::say($to, SendWords::of($send->page->kind, $key), $with),
            'step' => $step,
            'people' => $step === 'send' && $state->isOut() ? array_values(array_filter($answering, static fn (array $one): bool => $one['answer'] !== 'yes' && (! is_string($only) || $only === '' || $only === $one['id']))) : $people,
            'waiting' => $answering,
            'isSent' => $state->isOut(),
            'languages' => $languages,
            'chosen' => $chosen,
            'how' => $how,
            'mails' => $this->mail->delivers(),
            'ownerEmail' => (string) $this->user($request)->email,
            'owner' => array_combine($languages, array_map($send->ownerName(...), $languages)),
            'called' => static fn (string $person, string $in): string => FirstName::of($send->name($person, $in)) ?? $send->name($person, $in),
            'preview' => array_combine($languages, array_map(static fn (string $one): array => Preview::of($send->page, $one), $languages)),
            'site' => (string) parse_url((string) config('app.url'), PHP_URL_HOST),
            'seen' => $send->page->fingerprint(),
            'press' => Str::random(32),
            'project' => Client::query()->whereKey($send->projectId())->value('name'),
            // In a window of the app: back to Check, and out of it only by closing it.
            'inWindow' => $call !== null,
            'back' => $call !== null ? route('madad.window.calls.page.check', ['session' => $call, 'lang' => $language], false) : ClientResource::getUrl('view', ['record' => $send->projectId()], panel: 'app'),
            'here' => fn (array $with = []): string => $this->address($request, $send, $with),
            'to' => fn (string $route, array $with = []): string => route(InWindow::route($request, 'pages.'.$route), ['page' => $send->pageId, ...$with, 'lang' => $language], false),
            'no' => $no,
            'for' => $to,
            'typed' => $no === null ? [] : $request->only(['answers', 'message', 'phone', 'email', 'last4', 'locks', 'has_lock']),
            'shares' => (array) $request->session()->get('madad_shares', []),
            'when' => $this->clock($request, $language),
        ], $no === null ? 200 : 422)->withHeaders(self::PRIVATE + ['Content-Security-Policy' => str_replace("form-action 'self'; ", "form-action 'self' ".self::WHATSAPP.'; ', SecurityHeaders::publicCsp())]);
    }

    /** A moment as its owner reads it: "Thu 14 Jan, 8:12 AM", in their own zone, with the digits of the whole app. */
    private function clock(Request $request, string $language): \Closure
    {
        $format = new IntlDateFormatter($language.'@numbers=latn', IntlDateFormatter::NONE, IntlDateFormatter::NONE, new DateTimeZone($this->settings->timezoneFor($this->user($request))), IntlDateFormatter::GREGORIAN,
            $language === 'en' ? "EEE d MMM, h:mm\u{A0}a" : "EEE d MMM، h:mm\u{A0}a");

        return static fn (?int $at): string => $at === null ? '' : (string) $format->format($at);
    }
}
