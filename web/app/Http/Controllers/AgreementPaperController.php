<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\Madad\Agreed\LockState;
use App\Services\Madad\Agreed\Page;
use App\Services\Madad\Agreed\PageOnLink;
use App\Services\Madad\PageLinks;
use App\Services\Madad\Papers\AgreedPapers;
use App\Services\Madad\Papers\PaperLanguage;
use App\Services\Madad\Papers\PaperPdf;
use App\Services\Madad\Papers\PaperText;
use App\Services\Madad\Papers\PaperWord;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * A page after a call as a file (docs/MADAD_API.md, AG-10), for whoever has a link to it: behind Madad's public door, the link
 * and its lock, as the page itself. No name, price or topic stands in the name of a file or in a header.
 *
 * The PDF of an agreed page is made once and kept (AgreedPapers). Opening an address changes nothing: one that is not there yet
 * is asked for with a POST, which a page of ours sends by itself. Before everybody said yes a file is only the text as it stands.
 */
final class AgreementPaperController extends Controller
{
    private const WORD = 'application/vnd.openxmlformats-officedocument.wordprocessingml.document';

    /** Looks for a PDF for about a minute: the time between two rounds of the queue on a small server. */
    private const LOOKS = 14;

    public function __construct(private readonly PageLinks $pages, private readonly AgreedPapers $papers) {}

    public function pdf(Request $request, string $token): Response|RedirectResponse
    {
        ['link' => $link, 'page' => $page] = $this->pages->open($token) ?? abort(404);
        if ($this->pages->lock($link, $request) !== LockState::Open) {
            return $this->toThePage($token);
        }
        if (! PaperText::isAgreed($page->page)) {
            return self::file(PaperPdf::make(PaperText::of($page->page, AgreedPapers::zone($link->user_id))), 'application/pdf', $page->page, 'pdf');
        }
        $paper = $this->papers->find($link->agreement_id, $page->page->version(), $link->client_id, $link->user_id);

        return $paper === null ? $this->waiting($request, $token, $page, max(0, min(self::LOOKS + 1, $request->integer('look')))) : self::file($paper->file, 'application/pdf', $page->page, 'pdf');
    }

    /** Asks for a PDF that is not there: nobody made it yet, or making it went wrong. */
    public function make(Request $request, string $token): Response|RedirectResponse
    {
        ['link' => $link, 'page' => $page] = $this->pages->open($token) ?? abort(404);
        if ($this->pages->lock($link, $request) !== LockState::Open) {
            return $this->toThePage($token);
        }
        AgreedPapers::ask($link);

        return $this->waiting($request, $token, $page, 1);
    }

    public function word(Request $request, string $token): Response|RedirectResponse
    {
        ['link' => $link, 'page' => $page] = $this->pages->open($token) ?? abort(404);

        return $this->pages->lock($link, $request) !== LockState::Open ? $this->toThePage($token)
            : self::file(PaperWord::make(PaperText::of($page->page, AgreedPapers::zone($link->user_id))), self::WORD, $page->page, 'docx');
    }

    /** "agreed-page-v2-7F3K-Q9TA.pdf": which one it is, and nothing of what stands in it. */
    private static function file(string $bytes, string $type, Page $page, string $ending): Response
    {
        $name = (PaperText::isAgreed($page) ? 'agreed-page' : 'page').'-v'.$page->version().'-'.PaperText::code($page->fingerprint()).'.'.$ending;

        return response($bytes, 200, ['Content-Type' => $type, 'Content-Length' => (string) strlen($bytes), 'X-Content-Type-Options' => 'nosniff',
            'Content-Disposition' => ($ending === 'pdf' ? 'inline' : 'attachment').'; filename="'.$name.'"']);
    }

    /** The lock stands on the page itself. */
    private function toThePage(string $token): RedirectResponse
    {
        return redirect()->away(PageLinks::url($token));
    }

    /**
     * The PDF is not there yet. This page asks for it once by itself, looks again every few seconds, and opens it when it is there.
     *
     * @param  int  $looks  how often it looked since it asked; 0: it did not ask yet
     */
    private function waiting(Request $request, string $token, PageOnLink $page, int $looks): Response
    {
        $language = PaperLanguage::of($request, PaperText::languages($page->page));
        $address = PageLinks::url($token);
        $isLate = $looks > self::LOOKS;
        $answer = response()->view('papers.waiting', ['language' => $language, 't' => PaperText::words($language), 'page' => $address.'?lang='.$language,
            'pdf' => $address.'/pdf?lang='.$language, 'isAsked' => $looks > 0, 'isLate' => $isLate]);

        return $looks === 0 || $isLate ? $answer : $answer->header('Refresh', ($looks === 1 ? 2 : 5).'; url='.$address.'/pdf?lang='.$language.'&look='.($looks + 1));
    }
}
