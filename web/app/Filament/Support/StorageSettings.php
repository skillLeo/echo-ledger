<?php

declare(strict_types=1);

namespace App\Filament\Support;

use App\Services\Retention\RetentionChoice;
use App\Services\Storage\StorageAccount;
use App\Support\Formats;
use Illuminate\Support\HtmlString;

/**
 * Settings › Storage's words, the website's own (STO-C): the person's storage as GET /api/v1/storage counts it (their
 * counter against their plan + bonus + add-ons, 1024-based) and how long their recordings are kept (their own Keep recordings for, RET-01). The panel's Storage
 * row shows its line ("1.2 GB of 10 GB used · kept 30 days"), amber from the warning level and red when full.
 */
final class StorageSettings
{
    /**
     * The panel row's line and its colour: `is-warning` at the warning and urgent levels, `is-danger` when full.
     *
     * @return array{text: string, tone: string|null}
     */
    public static function line(SettingsContext $context): array
    {
        $account = app(StorageAccount::class);
        $userId = $context->user->id;
        $used = $account->usedBytes($userId);
        $total = $account->totalBytes($userId);
        $level = $account->level($used, $total);

        return [
            'text' => self::used($used, $total).' · '.self::kept(app(RetentionChoice::class)->effectiveDays($context->user, $context->workspaceId())),
            'tone' => match ($level) {
                'warning', 'urgent' => 'is-warning',
                'full' => 'is-danger',
                default => null,
            },
        ];
    }

    /** "1.2 GB of 10 GB used", or "1.2 GB used" when the storage is Unlimited. */
    public static function used(int $used, ?int $total): string
    {
        return $total === null
            ? __(':used used', ['used' => Formats::size($used)])
            : __(':used of :total used', ['used' => Formats::size($used), 'total' => Formats::size($total)]);
    }

    /** used() as HTML, each size in a <bdi> of its own: the sentence keeps the page's direction, a size stays whole. */
    public static function usedHtml(int $used, ?int $total): HtmlString
    {
        $sizes = ['%%USED%%' => Formats::size($used), '%%TOTAL%%' => $total === null ? '' : Formats::size($total)];
        $text = e($total === null ? __(':used used', ['used' => '%%USED%%']) : __(':used of :total used', ['used' => '%%USED%%', 'total' => '%%TOTAL%%']));

        return new HtmlString(strtr($text, array_map(fn (string $size): string => '<bdi>'.e($size).'</bdi>', $sizes)));
    }

    /** "kept 30 days", "kept 1 year", or "kept forever" when their recordings are never deleted (the plan's or their choice). */
    public static function kept(?int $days): string
    {
        return $days === null ? __('kept forever') : __('kept :time', ['time' => self::days($days)]);
    }

    /** "30 days", "1 year", in the console's language. */
    public static function days(int $days): string
    {
        return $days > 0 && $days % 365 === 0
            ? trans_choice(':count year|:count years', $n = intdiv($days, 365), ['count' => $n])
            : trans_choice(':count day|:count days', $days, ['count' => number_format($days)]);
    }
}
