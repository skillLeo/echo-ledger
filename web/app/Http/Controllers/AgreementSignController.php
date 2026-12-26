<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Madad\Agreed\LockState;
use App\Services\Madad\Agreed\PageLook;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\Reason;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\PageLinks;
use App\Services\Madad\Sending\Preview;
use App\Services\Madad\Signing\CannotSign;
use App\Services\Madad\Signing\Handwriting;
use App\Services\Madad\Signing\OtherSigns;
use App\Services\Madad\Signing\SignSwitch;
use App\Services\Madad\Signing\SignWords;
use Illuminate\Http\Exceptions\ThrottleRequestsException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * "Sign here" for the other person, behind their link and its lock (docs/MADAD_API.md, AG-11, picture 59 of the design). It shows
 * nothing about the code but where it went, covered. Whatever was wrong, what they drew and typed comes back, but never the code.
 */
final class AgreementSignController extends Controller
{
    public function __construct(private readonly PageLinks $pages, private readonly AgreementLinks $links, private readonly SignSwitch $switch) {}

    public function show(Request $request, string $token): Response|RedirectResponse
    {
        $signs = $this->opened($request, $token);

        return $signs instanceof RedirectResponse ? $signs : $this->sheet($request, $token, $signs);
    }

    public function press(Request $request, string $token): Response|RedirectResponse
    {
        $signs = $this->opened($request, $token);
        if ($signs instanceof RedirectResponse) {
            return $signs;
        }
        if (! AgreementPageController::isOurs($request)) {
            return $this->sheet($request, $token, $signs, 'not_saved', 422);
        }
        if (AgreementPageController::signedInAs($request, $signs->link->user_id)) {
            return $this->sheet($request, $token, $signs, 'own_here', 422);
        }
        try {
            if (self::text($request, 'do') === 'code') {
                $signs->sendCode($this->language($request, $signs));

                return $this->sheet($request, $token, $signs, isSent: true);
            }
            $request->boolean('tick') || throw new CannotSign('no_tick', 'tick');
            $hand = (self::text($request, 'way') === 'draw' ? Handwriting::drawn(self::text($request, 'drawn')) : Handwriting::typed(self::text($request, 'letters'))) ?? throw new CannotSign('no_mark', 'letters');
            $name = PageText::typed(mb_substr(mb_scrub(self::text($request, 'name')), 0, 200));
            if (preg_match_all('/\p{L}/u', $name) < 2 || mb_strlen($name) > 80) {
                throw new CannotSign('no_name', 'name');
            }
            $signs->sign(self::text($request, 'code'), self::text($request, 'fingerprint'), $name, $hand, self::text($request, 'digits'), $request->ip());
        } catch (CannotSign $no) {
            return $this->sheet($request, $token, $signs, $no->word, $no->word === 'codes_many' ? 429 : 422, field: $no->field);
        } catch (ThrottleRequestsException) {
            return $this->sheet($request, $token, $signs, 'codes_many', 429);
        } catch (Refused $no) {
            // The page that is there now says what became of it: another version, taken back, signed already, too old.
            if (in_array($no->reason, [Reason::OldVersion, Reason::TooOld, Reason::AlreadyAgreed, Reason::NotPossibleNow, Reason::TakenBack, Reason::Closed], true)) {
                return $this->toPage($request, $token);
            }

            return $this->sheet($request, $token, $signs, 'not_saved', 422);
        }

        return $this->toPage($request, $token, 'done')->withCookie($this->pages->known($signs->link));
    }

    /** What they sign, when the switch is on for its owner; to the page with its lock, or with what stands there, when there is nothing to sign. */
    private function opened(Request $request, string $token): OtherSigns|RedirectResponse
    {
        ['link' => $link, 'page' => $page] = (PageLinks::isOne($token) ? $this->pages->open($token) : null) ?? abort(404);
        $owner = User::query()->find($link->user_id);
        $signs = $owner !== null && $this->switch->isOn($owner, $link->workspace_id) ? OtherSigns::of($link, $page) : null;
        abort_if($signs === null, 404);
        if ($this->pages->lock($link, $request) !== LockState::Open) {
            return $this->toPage($request, $token);
        }

        return $signs->may() ? $signs : $this->toPage($request, $token, 'done');
    }

    private function toPage(Request $request, string $token, ?string $step = null): RedirectResponse
    {
        $lang = $request->query('lang');

        return redirect()->to("/m/a/{$token}?".http_build_query(array_filter(['step' => $step, 'lang' => is_string($lang) && in_array($lang, SignWords::LANGUAGES, true) ? $lang : null])), 303);
    }

    private function sheet(Request $request, string $token, OtherSigns $signs, ?string $note = null, int $status = 200, bool $isSent = false, ?string $field = null): Response
    {
        $language = $this->language($request, $signs);
        $page = $signs->on->page;
        $owner = $signs->on->shown[$language]['from'];
        $common = (require resource_path('views/agreement/words.php'))[$language];
        $isolate = static fn (string $value): string => "\u{2068}".$value."\u{2069}";
        $drawn = self::text($request, 'drawn');

        return response()->view('agreement.sign.page', [
            'token' => $token,
            'address' => PageLinks::url($token),
            'language' => $language,
            'languages' => [],
            'dir' => SignWords::isRightToLeft($language) ? 'rtl' : 'ltr',
            'preview' => Preview::of($page, $signs->link->language),
            // The frame of the page speaks with the words of the page.
            'say' => static fn (string $key): string => str_replace(':name', $isolate($owner), $common[$key]),
            'sign' => static fn (string $key, array $with = []): string => SignWords::say($language, $key, array_map($isolate, ['person' => $owner, ...$with])),
            'look' => new PageLook($page, $signs->person, $language),
            'signs' => $signs,
            'nameThere' => $signs->signing->details['people'][$signs->person]['name'] ?? '',
            'fingerprint' => $page->fingerprint(),
            // One form is one signature, however often it is sent.
            'code' => $this->links->code($signs->link),
            'note' => $note,
            'field' => $field,
            'isSent' => $isSent || ($request->isMethod('POST') && $note !== null && self::text($request, 'sent') === '1'),
            'way' => self::text($request, 'way') === 'type' ? 'type' : 'draw',
            'drawn' => Handwriting::drawn($drawn) === null ? '' : $drawn,
            'letters' => mb_substr(mb_scrub(self::text($request, 'letters')), 0, Handwriting::MOST_LETTERS),
            'name' => mb_substr(mb_scrub(self::text($request, 'name')), 0, 80),
            'isTicked' => $request->boolean('tick'),
        ], $status);
    }

    private function language(Request $request, OtherSigns $signs): string
    {
        $shown = $signs->on->shown;
        foreach ([$request->query('lang'), $signs->link->language, 'en'] as $one) {
            if (is_string($one) && isset($shown[$one]) && in_array($one, SignWords::LANGUAGES, true)) {
                return $one;
            }
        }

        return array_values(array_intersect(array_keys($shown), SignWords::LANGUAGES))[0] ?? 'en';
    }

    private static function text(Request $request, string $name): string
    {
        $text = $request->isMethod('POST') ? $request->post($name) : null;

        return is_string($text) ? $text : '';
    }
}
