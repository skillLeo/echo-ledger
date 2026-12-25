<?php

declare(strict_types=1);

namespace App\Services\Deletions;

use Closure;
use Illuminate\Contracts\Queue\Factory;
use Illuminate\Contracts\Queue\Queue;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Queue\NullQueue;
use Illuminate\Support\Facades\Event;

/**
 * While a restored copy is brought up to date (AfterRestore), the app's own erasers tell nobody: no email goes out, no item
 * comes up in anyone's Activity, no job is queued, and a copy at a speech company is only noted for deletion
 * (ProviderCopyEraser), so stt:reconcile asks for it once the site is open. Each person heard of it the first time.
 */
final class Silence
{
    private static bool $on = false;

    public static function on(): bool
    {
        return self::$on;
    }

    /** Hooks the emails and the Activity items. Called once at boot. */
    public static function listen(): void
    {
        Event::listen(MessageSending::class, static fn (): ?bool => self::$on ? false : null);
        // New ones, and old ones about to turn unread again; one that is read or resolved with its recording is saved.
        DatabaseNotification::saving(static fn (DatabaseNotification $item): ?bool => self::$on && $item->getAttribute('read_at') === null ? false : null);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $work
     * @return T
     */
    public static function during(Closure $work): mixed
    {
        $queue = app('queue');
        app()->instance('queue', new class implements Factory
        {
            public function connection($name = null): Queue
            {
                return new NullQueue;
            }
        });
        // A mailer keeps the queue it was made with.
        app('mail.manager')->forgetMailers();
        self::$on = true;
        try {
            return $work();
        } finally {
            self::$on = false;
            app()->instance('queue', $queue);
            app('mail.manager')->forgetMailers();
        }
    }
}
