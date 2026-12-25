<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ClientAgreementAnswer;
use App\Models\ClientAgreementLink;
use App\Models\User;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\AgreementOnPage;
use App\Services\SettingsRepository;
use App\Support\ServerNames;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Cookie\CookieValuePrefix;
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
 */
final class AgreementPageController extends Controller
{
    /** What the client may write under "Something is different" (the door of a project takes no more). */
    public const LETTERS = 500;

    /** Of a text that was too long, this much comes back into the field to be made shorter. */
    private const LETTERS_BACK = 2_000;

    private const RIGHT_TO_LEFT = ['ar', 'fa', 'he', 'ur'];

    public function __construct(private readonly AgreementLinks $links) {}

    public function show(Request $request, string $token): Response
    {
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
        ['link' => $link, 'page' => $page] = $this->links->open($token) ?? abort(404);
        $last = $this->links->lastAnswer($link, $page);
        $parts = [];
        foreach ($page->shown as $language => $shown) {
            $words = self::words((string) $language);
            $parts[(string) $language] = ['shown' => $shown, 't' => $words, 'dir' => self::direction((string) $language),
                'answered' => $last === null ? null : str_replace(':at', self::at($link, $last->created_at, $words), $words[$last->answer === 'yes' ? 'was_yes' : 'was_different'])];
        }

        return response()->view('agreement.copy', ['parts' => $parts, 'page' => $page, 'line' => self::line(...)])
            ->header('Content-Disposition', 'attachment; filename="agreement-record.html"');
    }

    private function page(Request $request, string $token, ClientAgreementLink $link, AgreementOnPage $page, string $step, ?ClientAgreementAnswer $last, ?string $note = null, int $status = 200): Response
    {
        $language = $this->language($request, $page);
        $words = self::words($language);
        $shown = $page->shown[$language];
        // A stranger's page: the name is somebody's words, kept apart from the sentence around it (its direction too).
        $say = fn (string $key): string => str_replace([':name', ':when', ':at'], ["\u{2068}".$shown['from']."\u{2069}", $shown['when'], $last === null ? '' : self::at($link, $last->created_at, $words)], $words[$key]);

        return response()->view('agreement.page', [
            'address' => ServerNames::onMain(fn (): string => url('/m/a/'.$token)),
            'page' => $page,
            'shown' => $shown,
            'language' => $language,
            'languages' => array_map(fn (string $one): string => self::words($one)['language'], array_combine(array_keys($page->shown), array_keys($page->shown))),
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

    /** One of the card's languages: the one asked for, else the browser's, else the card's first. */
    private function language(Request $request, AgreementOnPage $page): string
    {
        $all = array_map(strval(...), array_keys($page->shown));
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
