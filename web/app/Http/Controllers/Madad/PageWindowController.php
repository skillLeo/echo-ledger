<?php

declare(strict_types=1);

namespace App\Http\Controllers\Madad;

use App\Http\Controllers\Api\RecordingController;
use App\Http\Controllers\Controller;
use App\Http\Middleware\InWindow;
use App\Http\Middleware\SecurityHeaders;
use App\Models\User;
use App\Services\Madad\Checking\CheckPage;
use App\Services\Madad\Checking\CheckWords;
use App\Services\Madad\Window\PagePass;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/** The door of Check and Send in a window of the app (AG-17), and the sound of the one call behind it. The pages are those of the web. */
final class PageWindowController extends Controller
{
    private const PRIVATE = ['Cache-Control' => 'no-store, private', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer'];

    /** Says nothing about anybody. Its script hands over what stands behind the "#", which no server and no log ever sees. */
    public function door(Request $request): Response
    {
        $language = $this->language($request);

        return response()->view('madad.window.door', ['language' => $language, 'dir' => CheckWords::isRightToLeft($language) ? 'rtl' : 'ltr', 'say' => static fn (string $key): string => CheckWords::say($language, $key)])
            ->withHeaders(self::PRIVATE + ['Content-Security-Policy' => SecurityHeaders::publicCsp()]);
    }

    public function enter(Request $request): RedirectResponse|JsonResponse
    {
        $text = static fn (string $name): string => is_string($request->post($name)) ? $request->post($name) : '';
        $pass = PagePass::take($text('secret'), $text('proof'));
        $person = $pass?->person();
        if ($pass === null || $person === null || ! $pass->isOpen($person)) {
            throw new NotFoundHttpException; // never why
        }
        InWindow::be($person);
        CheckPage::of($pass->call, $person, $pass->workspace) ?? throw new NotFoundHttpException;
        // A new one: whoever knew the cookie from before the door has nothing with it.
        $request->session()->invalidate();
        $request->session()->put(InWindow::PASS, $pass->kept());
        $page = route('madad.window.calls.page.check', ['session' => $pass->call, 'lang' => $this->language($request), ...($text('how') === 'pdf' ? ['how' => 'pdf'] : [])], false);

        return $request->expectsJson() ? response()->json(['open' => $page], 200, self::PRIVATE) : redirect()->to($page, 303)->withHeaders(self::PRIVATE);
    }

    /** The recording of this call, for the minute beside a line. */
    public function sound(Request $request, string $session): BinaryFileResponse
    {
        /** @var User $person */
        $person = $request->user();
        $call = CheckPage::of($session, $person, (int) $person->current_workspace_id)?->call;
        $recording = $call?->primaryRecording;
        abort_if($recording === null || ! $recording->isReady() || $call->audio_deleted_at !== null, 404);

        return RecordingController::streamDecrypted($recording);
    }

    private function language(Request $request): string
    {
        $asked = $request->input('lang');

        return is_string($asked) && in_array($asked, CheckWords::LANGUAGES, true) ? $asked : 'en';
    }
}
