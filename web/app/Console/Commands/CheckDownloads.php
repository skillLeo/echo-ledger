<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\AppRelease;
use App\Support\Brand;
use App\Support\Formats;
use Illuminate\Console\Command;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * The check after a release (QA-H04: the site once had no builds, and the desktop updater, reading a 404, told everyone
 * they were up to date). Every platform has a build on the downloads page with its file there; the desktop updater
 * offers its newest signed version to Windows and both Macs; and the page, both update manifests and every file answer
 * from outside as visitors and the apps get them (over APP_URL), never a 404. With --app-version every one of them must
 * be that release. One plain line per check, OK or what is missing, and exit 1 when anything is.
 */
final class CheckDownloads extends Command
{
    protected $signature = 'echoledger:check-downloads
        {--app-version= : The release just published: every platform and both update manifests must offer this version}';

    protected $description = 'Checks that every app build is on the downloads page and that the apps\' update manifests offer the newest release';

    public function handle(): int
    {
        $want = $this->option('app-version') !== null ? AppRelease::bare((string) $this->option('app-version')) : null;
        /** @var array<string, AppRelease|null> $newest */
        $newest = [];
        foreach (AppRelease::PLATFORMS as $platform) {
            $newest[$platform] = AppRelease::latest($platform);
        }
        $updater = $this->updaterBuilds();

        $results = [
            ...array_map(fn (string $platform): array => $this->build($platform, $newest[$platform], $want), AppRelease::PLATFORMS),
            $this->updater($updater, $newest, $want),
            ...$this->fromOutside($newest, $updater),
        ];
        foreach ($results as [$ok, $line]) {
            $this->line(($ok ? 'OK       ' : 'MISSING  ').$line);
        }
        $passed = ! in_array(false, array_column($results, 0), true);
        $this->line($passed ? 'Ready: every build is published and offered.'
            : 'Not ready: publish what is missing (php artisan echoledger:publish-release), then run this again.');

        return $passed ? self::SUCCESS : self::FAILURE;
    }

    /**
     * The newest build of [$platform] on the page, with its file there.
     *
     * @return array{0: bool, 1: string}
     */
    private function build(string $platform, ?AppRelease $release, ?string $want): array
    {
        $label = AppRelease::CHECK_NAMES[$platform];
        if ($release === null) {
            return [false, "{$label}: no build published (php artisan echoledger:publish-release <file> --platform={$platform} …)."];
        }
        if (! Storage::disk('downloads')->exists($release->path)) {
            return [false, "{$label}: {$release->version} is listed, but {$release->file_name} is not in the downloads folder: publish it again."];
        }
        if ($want !== null && $release->version !== $want) {
            return [false, "{$label}: the newest build is {$release->version}, not {$want}."];
        }
        $code = $release->code !== null ? " (code {$release->code})" : '';

        return [true, "{$label}: {$release->version}{$code}, {$release->file_name}, ".Formats::size($release->bytes).'.'];
    }

    /**
     * The builds desktop.json offers: the newest signed version, with each platform signed for it.
     *
     * @return Collection<int, AppRelease>
     */
    private function updaterBuilds(): Collection
    {
        $signed = AppRelease::query()->whereIn('platform', array_keys(AppRelease::UPDATER_KEYS))->whereNotNull('signature')->get()
            ->sort(AppRelease::newestFirst(...))->values();
        $version = $signed->first()?->version;

        return $signed->where('version', $version)->values();
    }

    /**
     * desktop.json offers one version to Windows and both Macs, the newest build of each, with its file there.
     *
     * @param  Collection<int, AppRelease>  $offered
     * @param  array<string, AppRelease|null>  $newest
     * @return array{0: bool, 1: string}
     */
    private function updater(Collection $offered, array $newest, ?string $want): array
    {
        $name = 'Desktop updater (desktop.json)';
        $version = $offered->first()?->version;
        if ($version === null) {
            return [false, "{$name}: no signed desktop build, so it answers 404 and installed apps never update: publish each desktop build with --signature (a Mac with --updater-file too)."];
        }
        $labels = fn (array $platforms): string => self::together(array_map(fn (string $p): string => AppRelease::CHECK_NAMES[$p], $platforms));
        $unsigned = array_values(array_filter(array_keys(AppRelease::UPDATER_KEYS),
            fn (string $p): bool => $newest[$p] !== null && version_compare(AppRelease::bare($newest[$p]->version), AppRelease::bare($version), '>')));
        if ($unsigned !== []) {
            return [false, "{$name}: offers {$version}, but the newest {$labels($unsigned)} has no signature: publish it with --signature."];
        }
        $left = array_values(array_diff(array_keys(AppRelease::UPDATER_KEYS), $offered->pluck('platform')->all()));
        if ($left !== []) {
            return [false, "{$name}: offers {$version}, but not to {$labels($left)}: publish {$version} there with --signature."];
        }
        $gone = $offered->first(fn (AppRelease $r): bool => ! Storage::disk('downloads')->exists($r->updater_path ?? $r->path));
        if ($gone !== null) {
            return [false, "{$name}: {$gone->updaterName()} is not in the downloads folder: publish {$version} for ".AppRelease::CHECK_NAMES[$gone->platform].' again.'];
        }
        if ($want !== null && $version !== $want) {
            return [false, "{$name}: offers {$version}, not {$want}."];
        }

        return [true, "{$name}: offers {$version} to ".$labels(array_keys(AppRelease::UPDATER_KEYS)).'.'];
    }

    /**
     * The page, both manifests and every file as visitors and the apps get them, over APP_URL.
     *
     * @param  array<string, AppRelease|null>  $newest
     * @param  Collection<int, AppRelease>  $offered
     * @return list<array{0: bool, 1: string}>
     */
    private function fromOutside(array $newest, Collection $offered): array
    {
        $builds = array_values(array_filter($newest));
        $page = $this->fetch(route('downloads'));
        $pageLine = match (true) {
            ! $page instanceof Response => [false, 'The downloads page: '.$page],
            ! $page->successful() => [false, 'The downloads page: answers '.$page->status().'.'],
            default => (function () use ($page, $builds): array {
                $html = (string) $page->body();
                $unlinked = array_values(array_filter($builds,
                    fn (AppRelease $r): bool => ! str_contains($html, e(route('downloads.file', ['name' => $r->file_name])))));

                return match (true) {
                    $builds === [] => [true, 'The downloads page: answers, with no build to link yet.'],
                    $unlinked === [] => [true, 'The downloads page: links the newest build of each platform.'],
                    default => [false, 'The downloads page: no link to '.self::together(array_map(fn (AppRelease $r): string => $r->file_name, $unlinked)).'.'],
                };
            })(),
        };

        $manifests = [];
        $problems = [];
        foreach ([['desktop.json', route('downloads.desktop'), $offered->first()?->version], ['android.json', route('downloads.android'), $newest[AppRelease::ANDROID]?->version]] as [$file, $url, $version]) {
            if ($version === null) {
                continue;
            }
            $answer = $this->fetch($url);
            if (! $answer instanceof Response) {
                $problems[] = "{$file}: {$answer}";
            } elseif (! $answer->successful() || $answer->json('version') !== $version) {
                $problems[] = "{$file} answers ".$answer->status().($answer->successful() ? ' with '.(string) $answer->json('version') : '').", not {$version}";
            } else {
                $manifests[] = "{$file} {$version}";
            }
        }
        $manifestLine = match (true) {
            $problems !== [] => [false, 'The update manifests: '.implode('; ', $problems).'.'],
            $manifests === [] => [false, 'The update manifests: none to offer yet (no signed desktop build, no phone build).'],
            default => [true, 'The update manifests: '.self::together($manifests).'.'],
        };

        $names = array_values(array_unique([
            ...array_map(fn (AppRelease $r): string => $r->file_name, $builds),
            ...$offered->map(fn (AppRelease $r): string => $r->updaterName())->all(),
        ]));
        $broken = [];
        foreach ($names as $file) {
            $answer = $this->fetch(route('downloads.file', ['name' => $file]), head: true);
            if (! $answer instanceof Response || ! $answer->successful()) {
                $broken[] = $file.' ('.($answer instanceof Response ? $answer->status() : 'no answer').')';
            }
        }
        $filesLine = match (true) {
            $names === [] => [false, 'The files: none published yet.'],
            $broken !== [] => [false, 'The files: '.self::together($broken).' did not download.'],
            default => [true, 'The files: '.(count($names) === 1 ? 'the one published downloads.' : 'all '.count($names).' published download.')],
        };

        return [$pageLine, $manifestLine, $filesLine];
    }

    /** [$url]'s answer, or why there was none (this server could not reach itself). */
    private function fetch(string $url, bool $head = false): Response|string
    {
        try {
            $request = Http::timeout(15)->connectTimeout(5)->withHeaders(['User-Agent' => Brand::name().' downloads check']);

            return $head ? $request->head($url) : $request->get($url);
        } catch (Throwable) {
            return 'could not be reached from this server at '.$url.': open it in a browser to check.';
        }
    }

    /** @param  list<string>  $items  "A", "A and B", "A, B and C" */
    private static function together(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items).' and '.$last;
    }
}
