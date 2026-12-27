<?php

declare(strict_types=1);

namespace App\Livewire\Madad;

use App\Exceptions\ApiError;
use App\Models\Client;
use App\Models\User;
use App\Services\Madad\OldPapers as Reading;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Over the files of a project on the website (MM-03d): the long and older ones that nobody read, what each costs, and the yes
 * to that sum. Everything is asked and checked by App\Services\Madad\OldPapers, as for the apps; what the page sends back is
 * only what the person saw. It is there for whom the old calls are (OldCalls::shownFor).
 */
final class OldPapers extends Component
{
    #[Locked]
    public string $clientId = '';

    /** Why the last press did nothing, in the person's language. */
    #[Locked]
    public ?string $notice = null;

    /** They said yes here since the page was opened: how it ended stays on the page. */
    #[Locked]
    public bool $followed = false;

    /** @param  list<string>  $papers */
    public function read(array $papers, float $usd): void
    {
        $reading = $this->papers();
        $this->notice = null;
        try {
            $reading->read(array_values(array_filter($papers, is_string(...))), $usd);
            $this->followed = true;
        } catch (ApiError $e) {
            $this->notice = $e->said();
        } catch (NotFoundHttpException) {
            $this->notice = __('This file is no longer in this project, so nothing was read.');
        }
    }

    public function render(): View
    {
        return view('livewire.madad.old-papers', $this->papers()->shown());
    }

    private function papers(): Reading
    {
        $file = Client::query()->whereKey($this->clientId)->first();
        $person = auth()->user();

        return $person instanceof User && $file !== null && OldCalls::shownFor($file) ? Reading::of($file, $person) : throw new NotFoundHttpException;
    }
}
