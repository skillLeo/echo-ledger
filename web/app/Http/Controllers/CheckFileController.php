<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Http\Middleware\MadadPublicPage;
use App\Services\Madad\Papers\AgreedPapers;
use App\Services\Madad\Papers\CheckSwitch;
use App\Services\Madad\Papers\PaperLanguage;
use App\Services\Madad\Papers\PaperText;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Http\UploadedFile;

/**
 * Whether a PDF of an agreed page is the original (docs/MADAD_API.md, AG-10). Nobody signs in and nothing is kept. The browser
 * reads the file itself and sends only its SHA-256 and the mark in it; one without a script sends the file, which is read here
 * and gone with the request. The answer names no person and no page.
 */
final class CheckFileController extends Controller
{
    /** Ten times the largest PDF that a page can have. */
    private const LARGEST_KB = 10_240;

    public function __construct(private readonly CheckSwitch $switch, private readonly AgreedPapers $papers) {}

    public function show(Request $request): Response
    {
        return $this->page($request, null);
    }

    public function check(Request $request): Response
    {
        [$sha256, $mark, $file] = [$request->input('sha256'), $request->input('mark'), $request->file('file')];
        if (is_string($sha256) && preg_match('/\A[0-9a-f]{64}\z/', $sha256) === 1) {
            return $this->page($request, $this->papers->check($sha256, is_string($mark) && preg_match('/\A[0-9a-f]{32}\z/', $mark) === 1 ? $mark : null));
        }
        if (! $file instanceof UploadedFile || ! $file->isValid()) {
            return $this->page($request, null, isEmpty: true);
        }
        // Too large for one of ours: it need not be read.
        $bytes = $file->getSize() > self::LARGEST_KB * 1024 ? '' : (string) file_get_contents($file->getPathname());

        return $this->page($request, $this->papers->check(hash('sha256', $bytes), AgreedPapers::markIn($bytes)));
    }

    /** @param  array{is: 'original'|'changed'|'unknown', version: int|null}|null  $answer */
    private function page(Request $request, ?array $answer, bool $isEmpty = false): Response
    {
        abort_unless($this->switch->isOn(), 404);
        $language = PaperLanguage::of($request, ['en', 'ar', 'ur']);

        return response()->view('papers.check', ['language' => $language, 't' => PaperText::words($language), 'answer' => $answer, 'isEmpty' => $isEmpty], $isEmpty ? 422 : 200)
            ->withHeaders(MadadPublicPage::HEADERS);
    }
}
