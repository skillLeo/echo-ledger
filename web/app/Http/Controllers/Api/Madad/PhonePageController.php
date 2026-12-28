<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Madad;

use App\Http\Controllers\Controller;
use App\Models\Device;
use App\Services\Madad\Agreed\Kind;
use App\Services\Madad\Agreed\PageFields;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\Answering\AnswerPage;
use App\Services\Madad\Answering\CannotAnswer;
use App\Services\Madad\Checking\CannotCheck;
use App\Services\Madad\Checking\CheckPage;
use App\Services\Madad\Checking\CheckWords;
use App\Services\Madad\OnPhone\AnswerOnPhone;
use App\Services\Madad\OnPhone\CallOnPhone;
use App\Services\Madad\OnPhone\SendOnPhone;
use App\Services\Madad\Papers\AgreedPapers;
use App\Services\Madad\Papers\PaperPdf;
use App\Services\Madad\Papers\PaperText;
use App\Services\Madad\Reading\ReadForFacts;
use App\Services\Madad\Sending\CannotSend;
use App\Services\Madad\Sending\SendPage;
use App\Services\Madad\Sending\SendWords;
use App\Services\SettingsRepository;
use Closure;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use IntlDateFormatter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * The page after a call on the phone of its owner (docs/MADAD_API.md, AG-13): "What now?", "Check", "Send" and the answer. It is the
 * same page as in the browser and has no rule of its own. Looking changes nothing; each POST is one press. A page or a call that is
 * not theirs is there for nobody. An agreement to sign stays in the browser: a signature is not given here.
 *
 * @phpstan-import-type Typed from PageFields
 */
final class PhonePageController extends Controller
{
    private const PRIVATE = ['Cache-Control' => 'no-store, private'];

    public function __construct(private readonly SettingsRepository $settings) {}

    // ---- The call -----------------------------------------------------------------------------------------------------

    public function now(Request $request, string $session): JsonResponse
    {
        return $this->call($request, $this->check($request, $session));
    }

    /** The owner wants the page. Which voice is theirs can come along. */
    public function want(Request $request, ReadForFacts $reading, string $session): JsonResponse
    {
        $check = $this->check($request, $session);
        $voice = $request->input('voice');
        is_string($voice) && $voice !== '' ? $reading->iAm($check->call, $voice) : null;

        return $check->want($this->language($request)) ? $this->call($request, $this->check($request, $session)) : $this->notChecked($request, new CannotCheck('cannot_make'));
    }

    public function change(Request $request, string $session): JsonResponse
    {
        $check = $this->check($request, $session);
        $text = static fn (string $name): string => is_string($request->input($name)) ? $request->input($name) : '';
        try {
            // The counters of an answer come as numbers in JSON, and as text from a form.
            $check->press($text('do'), $text('id'), array_map(static fn (mixed $is): mixed => is_int($is) ? (string) $is : $is, $request->json()->all()));
        } catch (CannotCheck $no) {
            return $this->notChecked($request, $no);
        }

        return $this->call($request, $this->check($request, $session));
    }

    /** "Check" is done: the page is made, for its owner alone. Nothing goes out. */
    public function next(Request $request, string $session): JsonResponse
    {
        try {
            $id = $this->check($request, $session)->next(is_string($request->input('seen')) ? $request->input('seen') : '');
        } catch (CannotCheck $no) {
            return $this->notChecked($request, $no);
        }

        return $this->toSend($request, $id);
    }

    // ---- Send ---------------------------------------------------------------------------------------------------------

    public function toSend(Request $request, string $page): JsonResponse
    {
        return response()->json($this->onPhone($request, $this->sendPage($request, $page))->toArray(), 200, self::PRIVATE);
    }

    /** One press of the owner. The phone opens WhatsApp or its share sheet with what this gives, and they press Send there. */
    public function send(Request $request, string $page): JsonResponse
    {
        $send = $this->sendPage($request, $page);
        $order = $this->onPhone($request, $send)->order($request->json()->all());
        try {
            $open = $send->send($order);
        } catch (CannotSend $no) {
            return response()->json(['message' => SendWords::say($this->language($request), $no->word, ['person' => $send->name($order->to, $this->language($request))]), 'code' => $no->word, 'field' => $no->field], 422, self::PRIVATE);
        }

        return response()->json($this->onPhone($request, $send)->sent($order, $open, $this->sendPage($request, $page)), 200, self::PRIVATE);
    }

    /** "Yes, I did": the owner says that they pressed Send in WhatsApp. */
    public function pressed(Request $request, string $page): JsonResponse
    {
        $send = $this->sendPage($request, $page);
        $send->pressedInWhatsApp(is_string($request->input('to')) ? $request->input('to') : '');

        return $this->toSend($request, $page);
    }

    public function pdf(Request $request, AgreedPapers $papers, string $page): Response
    {
        $send = $this->sendPage($request, $page);
        $userId = (int) $this->device($request)->user_id;
        $kept = PaperText::isAgreed($send->page) ? $papers->find($page, $send->page->version(), $send->projectId(), $userId, $send->page->kind)?->file : null;
        $bytes = $kept ?? PaperPdf::make(PaperText::of($send->page, AgreedPapers::zone($userId)));

        return response($bytes, 200, self::PRIVATE + ['Content-Type' => 'application/pdf', 'Content-Length' => (string) strlen($bytes), 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => 'attachment; filename="'.PaperText::fileName($send->page, 'pdf').'"']);
    }

    // ---- The answer ---------------------------------------------------------------------------------------------------

    public function answer(Request $request, string $page): JsonResponse
    {
        return $this->shown($request, $this->answerPage($request, $page));
    }

    /** `look` writes the fair answer to what was chosen and saves nothing; `reply`, `take_back` and `close` are presses. */
    public function reply(Request $request, string $page): JsonResponse
    {
        $answer = $this->answerPage($request, $page);
        $language = $this->language($request);
        $text = static fn (string $name): string => is_scalar($request->input($name)) ? (string) $request->input($name) : '';
        $what = $text('do');
        // Only the owner makes a new version. There is one more than on the phone: by its first press, or from another window.
        if ($what === 'reply' && $answer->page->version() > (int) $text('version')) {
            return $this->shown($request, $answer);
        }
        [$chosen, $typed, $seen] = [self::strings($request->input('a')), self::offers($request->input('o')), $text('seen')];
        try {
            if ($what === 'look') {
                $theirs = $answer->languageOf($answer->whoSaid('changes')[0] ?? '');
                $note = $answer->fairNote($chosen, $typed, $seen, $language, $theirs);

                return response()->json(['note' => $note, 'language' => $theirs, 'means' => $theirs === $language ? '' : $answer->fairNote($chosen, $typed, $seen, $language, $language)], 200, self::PRIVATE);
            }
            match ($what) {
                'reply' => $answer->reply($chosen, $typed, $seen, $text('note'), $text('sure'), $language),
                'take_back', 'close' => $answer->end($seen, $what === 'take_back'),
                default => throw new NotFoundHttpException,
            };
        } catch (CannotAnswer $no) {
            // Somebody was quicker: what they chose was for another page, so the new one is read first.
            return response()->json((new AnswerOnPhone($answer, $language, $this->clock($request)))->refused($no), in_array($no->word, ['changed', 'over'], true) ? 409 : 422, self::PRIVATE);
        } catch (Refused) {
            return response()->json((new AnswerOnPhone($answer, $language, $this->clock($request)))->refused(new CannotAnswer('not_sent')), 422, self::PRIVATE);
        }

        return $this->shown($request, $this->answerPage($request, $page));
    }

    // ---- Who may ------------------------------------------------------------------------------------------------------

    private function device(Request $request): Device
    {
        /** @var Device */
        return $request->user();
    }

    private function check(Request $request, string $session): CheckPage
    {
        $device = $this->device($request);

        return CheckPage::of($session, $device->user, (int) $device->workspace_id) ?? throw new NotFoundHttpException;
    }

    private function sendPage(Request $request, string $page): SendPage
    {
        $device = $this->device($request);
        $send = SendPage::of($page, (int) $device->workspace_id, $device->user);

        return $send === null || $send->page->kind === Kind::Agreement ? throw new NotFoundHttpException : $send;
    }

    private function answerPage(Request $request, string $page): AnswerPage
    {
        $device = $this->device($request);
        $answer = AnswerPage::of($page, (int) $device->workspace_id, $device->user);

        return $answer === null || $answer->page->kind === Kind::Agreement ? throw new NotFoundHttpException : $answer;
    }

    // ---- What is said -------------------------------------------------------------------------------------------------

    private function call(Request $request, CheckPage $check): JsonResponse
    {
        return response()->json((new CallOnPhone($check, $this->device($request)->user, $this->language($request)))->toArray(), 200, self::PRIVATE);
    }

    private function notChecked(Request $request, CannotCheck $no): JsonResponse
    {
        return response()->json(['message' => CheckWords::say($this->language($request), $no->word), 'code' => $no->word, 'field' => $no->field], $no->status, self::PRIVATE);
    }

    private function onPhone(Request $request, SendPage $send): SendOnPhone
    {
        return new SendOnPhone($send, $this->language($request), $this->clock($request));
    }

    private function shown(Request $request, AnswerPage $answer): JsonResponse
    {
        return response()->json((new AnswerOnPhone($answer, $this->language($request), $this->clock($request)))->toArray(), 200, self::PRIVATE);
    }

    /** The language of the app: it says it with each request. */
    private function language(Request $request): string
    {
        return CheckWords::language(is_string($request->query('lang')) ? $request->query('lang') : null);
    }

    /** A moment as the owner reads it, in their own zone: "Tue 5 Jan, 2:55 PM". */
    private function clock(Request $request): Closure
    {
        $language = $this->language($request);
        $format = new IntlDateFormatter($language.'@numbers=latn', IntlDateFormatter::NONE, IntlDateFormatter::NONE, new DateTimeZone($this->settings->timezoneFor($this->device($request)->user)), IntlDateFormatter::GREGORIAN,
            $language === 'en' ? "EEE d MMM, h:mm\u{A0}a" : "EEE d MMM، h:mm\u{A0}a");

        return static fn (?int $at): string => $at === null ? '' : (string) $format->format($at);
    }

    /** @return array<string, Typed> what was typed for an offer, by the id of the change */
    private static function offers(mixed $typed): array
    {
        return array_map(static fn (array $one): array => array_intersect_key(self::strings($one), array_flip(PageFields::NAMES)), array_filter(is_array($typed) ? $typed : [], is_array(...)));
    }

    /** @return array<string, string> */
    private static function strings(mixed $typed): array
    {
        return array_map(static fn (string $one): string => mb_scrub(substr($one, 0, 4 * AnswerPage::LETTERS)), array_filter(is_array($typed) ? $typed : [], is_string(...)));
    }
}
