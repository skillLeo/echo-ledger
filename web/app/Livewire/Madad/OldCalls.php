<?php

declare(strict_types=1);

namespace App\Livewire\Madad;

use App\Exceptions\ApiError;
use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\Madad\OldCalls as Reading;
use App\Services\Workspaces\ConsoleAccess;
use App\Services\Workspaces\CurrentWorkspace;
use Closure;
use Illuminate\Contracts\View\View;
use Livewire\Attributes\Locked;
use Livewire\Component;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * Over the recordings of a project on the website (MM-15c): what reading its old calls costs, the yes to that sum, how far
 * it is, and "Which one is you?". Everything is asked and checked by App\Services\Madad\OldCalls, as for the apps; what the
 * page sends back is only what the person saw.
 */
final class OldCalls extends Component
{
    #[Locked]
    public string $clientId = '';

    /** Why the last press did nothing, in the person's language. */
    #[Locked]
    public ?string $notice = null;

    /** Something was read or stopped here since the page was opened: how it ended stays on the page. */
    #[Locked]
    public bool $followed = false;

    /** For the one who made the project, in the whole console, once Madad is open for them. */
    public static function shownFor(Client $file): bool
    {
        $person = auth()->user();

        return config('madad.open') === true && $person instanceof User && ! ConsoleAccess::readOnly() && $file->archived_at === null
            && (int) $file->user_id === (int) $person->id && (int) $file->workspace_id === (int) CurrentWorkspace::id()
            && app(InterfaceFlags::class)->active(InterfaceFlags::MD_PEOPLE, $person, (int) $file->workspace_id);
    }

    public function read(int $calls, float $usd): void
    {
        $this->tried(static fn (Reading $old) => $old->read($calls, $usd));
        $this->followed = $this->followed || $this->notice === null;
    }

    public function stop(): void
    {
        $this->tried(static fn (Reading $old) => $old->stop());
    }

    public function voice(string $recording, ?string $voice, float $usd): void
    {
        $file = $this->file();
        $of = CaptureSession::query()->whereKey($recording)->where(['client_id' => $file->id, 'workspace_id' => $file->workspace_id, 'user_id' => $file->user_id])->first() ?? throw new NotFoundHttpException;
        $this->tried(static fn (Reading $old) => $old->answer($of, $voice, $usd));
    }

    public function render(): View
    {
        return view('livewire.madad.old-calls', $this->old()->shown());
    }

    /** @param  Closure(Reading): void  $do */
    private function tried(Closure $do): void
    {
        $this->notice = null;
        try {
            $do($this->old());
        } catch (ApiError $e) {
            $this->notice = $e->said();
        }
    }

    private function old(): Reading
    {
        $person = auth()->user();

        return $person instanceof User ? Reading::of($this->file(), $person) : throw new NotFoundHttpException;
    }

    private function file(): Client
    {
        $file = Client::query()->whereKey($this->clientId)->first();

        return $file !== null && self::shownFor($file) ? $file : throw new NotFoundHttpException;
    }
}
