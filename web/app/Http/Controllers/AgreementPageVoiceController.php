<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ClientAgreementLink;
use App\Models\ClientAgreementVoice;
use App\Models\User;
use App\Services\Madad\Agreed\LockState;
use App\Services\Madad\Agreed\NotClear;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageChanges;
use App\Services\Madad\Agreed\PageLook;
use App\Services\Madad\Agreed\PageMarks;
use App\Services\Madad\Agreed\PageOnLink;
use App\Services\Madad\Agreed\PageText;
use App\Services\Madad\Agreed\Refused;
use App\Services\Madad\AgreementLinks;
use App\Services\Madad\PageFiles;
use App\Services\Madad\PageLinks;
use App\Services\Madad\Sending\Preview;
use App\Services\Madad\Voice\Ask;
use App\Services\Madad\Voice\PageVoices;
use App\Services\Madad\Voice\SaidChanges;
use App\Services\SettingsRepository;
use DateTimeZone;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Throwable;

/**
 * "Say it": the other person speaks about a page after a call instead of writing (docs/MADAD_API.md, AG-08b), behind Madad's
 * public door. First the page's own script brings the sound; then it is heard, and they see what Madad understood, with a question
 * wherever that is not sure. Nothing is sent from here and no line changes: the list they agree with goes on to the page
 * (AgreementPageController), and only its Send sends it. Whatever this address cannot take leads back to their list there.
 *
 * The list from before, the message and their answers travel in the form from step to step.
 */
final class AgreementPageVoiceController extends Controller
{
    /** What came in one field: more is refused before anything reads it. */
    private const BYTES = 64 * 1024;

    private const LETTERS = 500;

    /** What they can write under a question, beside a line that goes. */
    private const TYPED = ['group', 'who', 'text', 'money', 'unit', 'percent', 'date', 'time', SaidChanges::OUT, SaidChanges::BACK];

    private const FIELDS = ['fingerprint', 'code', 'changes', 'before', 'picks', 'files', 'name', 'voice', 'said', 'do'];

    public function __construct(private readonly PageLinks $pages, private readonly PageVoices $voices, private readonly PageFiles $files) {}

    /** With `Upload-Code`: the sound, as raw bytes. Without it: a step of the form. */
    public function store(Request $request, string $token): Response|JsonResponse
    {
        ['link' => $link, 'page' => $page] = PageLinks::isOne($token) ? $this->pages->open($token) ?? abort(404) : abort(404);

        return $request->headers->has('Upload-Code') ? $this->sound($request, $link, $page) : $this->step($request, $token, $link, $page);
    }

    private function sound(Request $request, ClientAgreementLink $link, PageOnLink $page): JsonResponse
    {
        [$sha256, $fingerprint] = [(string) $request->header('Upload-Chunk-Sha256'), (string) $request->header('Upload-Page')];
        $body = $request->getContent(true);
        try {
            if (! $this->isTheirs($request, $link, (string) $request->header('Upload-Code')) || preg_match('/\A[0-9a-f]{64}\z/', $sha256) !== 1 || ! is_resource($body)) {
                throw new NotClear('voice_again');
            }

            return response()->json(['id' => $this->voices->keep($link, $page, $fingerprint, $sha256, $body)->id]);
        } catch (NotClear $notClear) {
            $note = $notClear->note;
        } catch (Refused) {
            $note = 'changed'; // another version, everybody's yes, or the link was taken back
        }

        return response()->json(['note' => $note, 'say' => self::words($request, $link, $page)[$note]], 422);
    }

    private function step(Request $request, string $token, ClientAgreementLink $link, PageOnLink $page): Response
    {
        $sent = array_map(static fn (string $name): string => is_string($request->post($name)) ? $request->post($name) : '', array_combine(self::FIELDS, self::FIELDS));
        [$do, $which, $choice] = [...explode(':', $sent['do'], 3), '', ''];
        // The page itself says what is wrong with the press, or shows the version that stands there now.
        if (! $this->isTheirs($request, $link, $sent['code']) || max(array_map(strlen(...), $sent)) > self::BYTES || ! self::isOpenFor($page, $link, $sent['fingerprint'])) {
            return $this->back($request, $token);
        }
        try {
            // An empty list is an empty field, and those arrive as null: only whether it is there tells that they spoke already.
            $picks = $sent['picks'] === '' ? [] : PageText::read($sent['picks']);
            $list = PageChanges::read($page->page, $request->request->has('before') ? $sent['before'] : $sent['changes'], is_array($picks) ? $picks : []);
        } catch (Refused) {
            return $this->back($request, $token);
        }
        $voice = $this->voices->find($link, $do === 'hear' ? $which : $sent['voice']);
        if ($voice !== null && $voice->fingerprint !== $page->page->fingerprint()) {
            $voice = null;
        }
        if ($do === 'say' || $do === 'again' || $voice === null) {
            if ($do === 'again' && $voice !== null) {
                $this->voices->forget($voice);
            }

            return $this->voices->isOffered($link) ? $this->view($request, $token, $link, $page, 'say', $list, $which, in_array($do, ['say', 'again', 'list'], true) ? null : 'voice_again') : $this->back($request, $token);
        }
        if ($voice->state !== ClientAgreementVoice::HEARD) {
            try {
                $voice = $this->voices->hear($voice, $link, $page->page, self::languageOf($request, $link, $page));
            } catch (NotClear $notClear) {
                return $this->view($request, $token, $link, $page, $notClear->note === 'voice_later' ? 'later' : 'say', $list, note: $notClear->note, voice: $voice);
            }
            // It took seconds: another version may stand there now, or the link was taken back.
            ['page' => $page] = $this->pages->open($token) ?? abort(404);
            if (! self::isOpenFor($page, $link, $sent['fingerprint'])) {
                return $this->back($request, $token);
            }
        }
        $answers = self::answersIn($sent['said']);
        $answer = match ($do) {
            'pick' => $this->said($request, $link, $page, $list, $voice, $answers)->ask($which)?->choices[$choice]['typed'] ?? null,
            'stay' => SaidChanges::STAYS,
            // A field they emptied comes as null. It is an answer that misses something, and never "Leave it as it is".
            'own' => is_array($request->post('f')) ? self::typed(array_map(static fn (mixed $text): mixed => $text ?? '', $request->post('f'))) ?: null : null,
            default => null,
        };

        return $this->view($request, $token, $link, $page, 'heard', $list, voice: $voice, answers: $answer === null || preg_match('/\Ap[0-9]{1,2}\z/', $which) !== 1 ? $answers : [...$answers, $which => $answer]);
    }

    /** Their list on the page itself, as it was before they spoke. */
    private function back(Request $request, string $token): Response
    {
        $request->request->add(['do' => 'list', 'answer' => '', ...($request->request->has('before') ? ['changes' => $request->post('before')] : [])]);

        return app(AgreementPageController::class)->answer($request, $token);
    }

    /**
     * @param  'say'|'later'|'heard'  $step
     * @param  array<string, array<string, string>>  $answers
     */
    private function view(Request $request, string $token, ClientAgreementLink $link, PageOnLink $page, string $step, PageChanges $list, string $which = '', ?string $note = null, ?ClientAgreementVoice $voice = null, array $answers = []): Response
    {
        $language = self::languageOf($request, $link, $page);
        $words = self::words($request, $link, $page);
        $person = (string) $link->person;
        $said = $step === 'heard' && $voice !== null ? $this->said($request, $link, $page, $list, $voice, $answers) : null;
        $all = $said === null ? $list : $said->list;
        $marks = new PageMarks($all, $person, $language);
        preg_match_all('/\b[0-9a-z]{26}\b/', is_string($request->post('files')) ? $request->post('files') : '', $files);
        $say = static fn (string $key): string => str_replace(':name', "\u{2068}".$page->shown[$language]['from']."\u{2069}", $words[$key]);

        return response()->view('agreement.after.voice', [
            'address' => PageLinks::url($token),
            'language' => $language,
            'languages' => array_map(static fn (string $one): string => self::all()[$one]['language'] ?? $one, array_combine(array_map(strval(...), array_keys($page->shown)), array_map(strval(...), array_keys($page->shown)))),
            'dir' => in_array($language, ['ar', 'ur'], true) ? 'rtl' : 'ltr',
            'preview' => Preview::of($page->page, $link->language),
            'say' => $say,
            'look' => new PageLook($page->page, $person, $language),
            'version' => $page->page->version(),
            'toSign' => false,
            'step' => $step,
            'note' => $note,
            'which' => $which,
            'before' => $list,
            'list' => $all,
            'marks' => $marks,
            'said' => $said,
            'asks' => array_map(fn (Ask $ask): array => $this->shown($ask, $marks, $say), $said->asks ?? []),
            'answers' => $said === null ? '{}' : json_encode((object) $answers, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
            'voice' => $voice,
            'heard' => $said === null ? '' : $voice->words()->first,
            'fingerprint' => $page->page->fingerprint(),
            'code' => is_string($request->post('code')) ? $request->post('code') : '',
            'picks' => json_encode($all->picks, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            'files' => $this->files->ready($link, array_values(array_unique($files[0]))),
            'named' => is_string($request->post('name')) ? mb_substr(mb_scrub($request->post('name')), 0, self::LETTERS) : '',
            'isForTwo' => $page->page->others === [$person],
            'letters' => self::LETTERS,
            // Whoever is asked to say it again can: only an answer that is no refusal may use the microphone (SecurityHeaders).
        ], $note === 'voice_write' ? 422 : 200);
    }

    /**
     * What one question looks like.
     *
     * @param  callable(string): string  $say
     * @return array<string, mixed>
     */
    private function shown(Ask $ask, PageMarks $marks, callable $say): array
    {
        $sheet = $marks->sheet($ask->which, null) ?? [];
        $choices = array_map(static fn (array $choice): string => "\u{2068}".$choice['says']."\u{2069}", $ask->choices);

        return [
            'id' => $ask->id,
            'about' => $sheet['about'] ?? '',
            'now' => $sheet['says'] ?? '',
            'unit' => $sheet['unit'] ?? '',
            'units' => $sheet['units'] ?? [],
            'people' => $sheet['people'] ?? [],
            'said' => $ask->said,
            'asks' => match (true) {
                $ask->about === 'out' => $say('ask_out'),
                $ask->about === 'who' => $say('who_does'),
                count($choices) === 2 => str_replace([':a', ':b'], array_values($choices), $say('ask_two')),
                count($choices) === 1 => str_replace(':a', array_values($choices)[0], $say('ask_one')),
                default => $say('fix'),
            },
            'choices' => array_map(static fn (array $choice): string => $ask->about === 'out' ? $say('line_out') : $choice['says'], $ask->choices),
            'fields' => $ask->fields,
            'needs' => $ask->needs,
            'note' => $ask->note,
        ];
    }

    /** @param  array<string, array<string, string>>  $answers */
    private function said(Request $request, ClientAgreementLink $link, PageOnLink $page, PageChanges $list, ClientAgreementVoice $voice, array $answers): SaidChanges
    {
        return SaidChanges::of($list, $voice->words(), $answers, (string) $link->person, self::languageOf($request, $link, $page),
            // "Tomorrow" is counted from the day on which they said it, where they are.
            $voice->created_at->copy()->setTimezone(self::zoneOf($page->page, $link))->format('Y-m-d'));
    }

    private static function zoneOf(Page $page, ClientAgreementLink $link): DateTimeZone
    {
        $call = $page->body()['call'] ?? [];
        try {
            return new DateTimeZone((string) ($call['other_zone'] ?? $call['zone'] ?? ''));
        } catch (Throwable) {
            return new DateTimeZone(app(SettingsRepository::class)->timezoneFor(User::query()->find($link->user_id)));
        }
    }

    /**
     * What they answered so far, from the form.
     *
     * @return array<string, array<string, string>>
     */
    private static function answersIn(string $json): array
    {
        $all = json_decode($json === '' ? '{}' : $json, true, 4);
        $answers = [];
        foreach (is_array($all) ? $all : [] as $id => $typed) {
            $answer = self::typed($typed);
            // An answer of which nothing is known is none, and never "Leave it as it is".
            if (is_array($typed) && preg_match('/\Ap[0-9]{1,2}\z/', (string) $id) === 1 && ($answer !== [] || $typed === SaidChanges::STAYS)) {
                $answers[(string) $id] = $answer;
            }
        }

        return $answers;
    }

    /** @return array<string, string> */
    private static function typed(mixed $typed): array
    {
        $typed = array_filter(array_intersect_key(is_array($typed) ? $typed : [], array_flip(self::TYPED)), is_string(...));

        // One letter more than a line takes, so that too much is told and not cut off.
        return array_map(static fn (string $text): string => mb_substr(mb_scrub(substr($text, 0, 8 * self::LETTERS)), 0, self::LETTERS + 1), $typed);
    }

    /** From our own page, opened by this person through the lock, and not by its owner. */
    private function isTheirs(Request $request, ClientAgreementLink $link, string $code): bool
    {
        return AgreementPageController::isOurs($request) && ! AgreementPageController::signedInAs($request, $link->user_id)
            && $this->pages->lock($link, $request) === LockState::Open && AgreementLinks::pressOf($link, $code) !== null;
    }

    private static function isOpenFor(PageOnLink $page, ClientAgreementLink $link, string $fingerprint): bool
    {
        return in_array($link->person, $page->page->others, true) && ! $page->page->state()->isAgreed() && $page->page->fingerprint() === $fingerprint;
    }

    private static function languageOf(Request $request, ClientAgreementLink $link, PageOnLink $page): string
    {
        $language = AgreementPageController::sentence('code', $request, $link, $page);

        return isset($page->shown[$language]) ? $language : (string) array_key_first($page->shown);
    }

    /** @return array<string, string> the page's own words, and those for a voice */
    private static function words(Request $request, ClientAgreementLink $link, PageOnLink $page): array
    {
        return self::all()[AgreementPageController::sentence('code', $request, $link, $page)];
    }

    /** @return array<string, array<string, string>> by language */
    private static function all(): array
    {
        static $all = null;

        return $all ??= array_replace_recursive(require resource_path('views/agreement/words.php'), require resource_path('views/agreement/after/voice-words.php'));
    }
}
