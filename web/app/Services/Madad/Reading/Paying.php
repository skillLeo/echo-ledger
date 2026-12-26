<?php

declare(strict_types=1);

namespace App\Services\Madad\Reading;

use App\Models\Client;
use App\Models\UsageLedgerEntry;
use App\Services\ClientAi\ClientWorkspace;
use App\Services\Madad\AiSteps;
use App\Services\Madad\Spending;
use Closure;

/**
 * What stands before every question about the words of a finished call or a paper: the switch and the limits of Admin › AI in
 * calls, then what one call and a month may cost (Spending), and the credits of the plan. One job at a time reads a source, so nobody else counts beside it.
 *
 * @phpstan-import-type Worst from FactModel
 */
final class Paying
{
    /** The row of AiSteps. */
    public const STEP = 'after_call';

    public function __construct(private readonly AiSteps $steps, private readonly ClientWorkspace $workspace, private readonly Spending $spending) {}

    /** Whether finished calls and papers are read at all now. */
    public function isOn(): bool
    {
        return $this->steps->isOn(self::STEP);
    }

    /** Why no question at all would go out now, in the fixed word of a source; null: one may. To be asked before something else is paid for it. */
    public function whyNot(): ?string
    {
        return match (true) {
            ! $this->isOn() => 'key',
            $this->steps->ask(self::STEP, 0, 0.0, 0.0) === null => 'busy', // The company told us to wait.
            default => null,
        };
    }

    /**
     * What FactModel::read pays its question with: [$recordingId] for the words of a call, none for those of a paper.
     *
     * @return Closure(Worst, Closure(int): array<string, mixed>): array<string, mixed> the question gets the milliseconds it may take
     */
    public function of(Client $file, string $purpose, ?string $recordingId = null): Closure
    {
        return fn (array $worst, Closure $call): array => $this->pay($file, $purpose, $recordingId, $worst, $call);
    }

    /**
     * @param  Worst  $worst
     * @param  Closure(int): array<string, mixed>  $call
     * @return array<string, mixed>
     */
    private function pay(Client $file, string $purpose, ?string $recordingId, array $worst, Closure $call): array
    {
        $ms = $this->mayTake($worst, 'client_'.$purpose, $recordingId);

        return $this->spend($file, $purpose, $recordingId, $worst, static fn (): array => $call($ms));
    }

    /**
     * The pictures of a paper's pages are paid like its other questions. Their own switches and times stand with who asks them.
     *
     * @param  Worst  $worst
     * @param  Closure(): array<string, mixed>  $call
     * @return array<string, mixed>
     */
    public function pages(Client $file, array $worst, Closure $call): array
    {
        return $this->spend($file, 'paper_pages', null, $worst, $call);
    }

    /**
     * @param  Worst  $worst
     * @param  Closure(): array<string, mixed>  $call
     * @return array<string, mixed>
     */
    private function spend(Client $file, string $purpose, ?string $recordingId, array $worst, Closure $call): array
    {
        $payer = ['user' => (int) $file->user_id, 'workspace' => (int) $file->workspace_id, 'client' => $file->id, 'session' => $recordingId];

        return $this->workspace->spend($payer, $purpose, $worst, $call, may: fn () => $this->spending->check($payer, $worst));
    }

    /**
     * Read anew right before each question: a long call takes minutes. What a paper may cost says the person who saw its price
     * (PaperPrice), so only one question of it is held against the limits.
     *
     * @param  Worst  $worst
     */
    private function mayTake(array $worst, string $useCase, ?string $recordingId): int
    {
        // No reading goes on for a day: a call that is read anew begins at nothing.
        $asked = $recordingId === null ? null : UsageLedgerEntry::query()->withoutGlobalScopes()->where(['capture_session_id' => $recordingId, 'use_case' => $useCase])->where('occurred_at', '>', now()->subDay())
            ->selectRaw('count(*) as asks, coalesce(sum(cost_usd), 0) as usd')->toBase()->first();
        [$asks, $cents] = [(int) ($asked->asks ?? 0), 100 * (float) ($asked->usd ?? 0)];
        $next = Spending::priceOf($worst);
        $may = $this->steps->ask(self::STEP, $asks, $cents, $next);
        if ($may !== null) {
            return (int) $may['timeout_ms'];
        }
        $limits = (array) $this->steps->row(self::STEP);

        throw new NotRead(match (true) {
            ! $this->isOn() => 'key',
            $asks >= $limits['most_asks'] || $cents + $next > $limits['most_cents'] => 'money',
            default => 'busy', // The company told us to wait.
        }, later: true, asked: false);
    }
}
