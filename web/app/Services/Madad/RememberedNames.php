<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Exceptions\ApiError;
use App\Http\Controllers\Api\VocabularyController;
use App\Models\Client;
use App\Models\ClientKeyterm;
use App\Models\User;
use App\Services\InterfaceFlags;
use App\Services\TextReplacements;
use App\Services\TranscriptEditor;
use App\Stt\KeytermPolicy;
use Illuminate\Support\Facades\DB;

/**
 * "Remember this for Khalid?" after a corrected name (`md_people`, docs/MADAD_API.md, MA-10d). A correction only rewrites the
 * text of later transcripts; a live call goes by the person's own words (SttManager::keytermsFor()). So a name somebody says
 * Yes to goes there too, and the next call hears it right.
 */
final class RememberedNames
{
    /** The person's words hold it now. */
    public const LISTED = 'listed';

    /** The person has as many words as fit: the correction stands, and a live call may still get the name wrong. */
    public const FULL = 'full';

    public function __construct(private readonly InterfaceFlags $flags) {}

    public function isOn(?User $user, ?int $workspaceId = null): bool
    {
        return $user !== null && $this->flags->active(InterfaceFlags::MD_PEOPLE, $user, $workspaceId);
    }

    /**
     * Whether [$words] may be a name: it has a capital letter, or it is written in a script that knows none (Arabic, Urdu).
     * Never one with a number, in digits or in words: an engine leans towards its words and would hear 5,000 where 4,000 was said.
     */
    public static function mayBeName(string $words): bool
    {
        return preg_match('/[\p{Lu}\p{Lt}\p{Lo}]/u', $words) === 1 && ! KeytermPolicy::carriesNumber($words) && KeytermPolicy::validate($words) === null;
    }

    /**
     * Which of the corrections in [$learn] may be offered as a rule. Not one that turns somebody of this project into somebody
     * else: "Bilal" is right in every other line. The line the person typed it in is changed all the same. One that takes an older
     * rule back is always offered: else the wrong rule would stay.
     *
     * @param  list<array{from: string, to: string, ...}>  $learn
     * @return list<array{from: string, to: string, ...}>
     */
    public function offered(Client $person, array $learn): array
    {
        if ($learn === []) {
            return [];
        }
        $names = $person->contacts()->pluck('name')->filter()->map(static fn (string $name): string => mb_strtolower($name));
        $people = $names->merge($names->flatMap(static fn (string $name): array => preg_split('/\s+/u', $name) ?: []))->all();
        $known = [...$people, ...array_map(mb_strtolower(...), $person->keytermList())];

        $back = array_map(static fn (array $rule): string => mb_strtolower($rule['to']."\n".$rule['from']), TextReplacements::rules($person->replacements));

        return array_values(array_filter($learn, static function (array $rule) use ($people, $known, $back): bool {
            [$from, $to] = [mb_strtolower($rule['from']), mb_strtolower($rule['to'])];

            return in_array("{$from}\n{$to}", $back, true) || (! in_array($from, $people, true) && ! (in_array($from, $known, true) && in_array($to, $known, true)));
        }));
    }

    /**
     * The newest correction of [$person] counts for the older ones too. They run after it on the same text, so one that writes what
     * is wrong by now would bring it back: after "Khalid > Khaled" and then "Khaled > Khalid" every Khalid became Khaled. An older
     * one finds and writes what is right now, or goes when that is the same; and the wrong word it had put among the words goes.
     * One that would change what the newest one writes goes too: after "Khalid > Khaled" and then "Halid > Khalid" Khalid is right.
     */
    private function settleOlder(Client $person, string $words): void
    {
        $rules = TextReplacements::rules($person->replacements);
        if ($rules === [] || $rules[0]['to'] !== trim($words)) {
            return;
        }
        $newest = $rules[0];
        $pattern = TranscriptEditor::pattern($newest['from'], $newest['match_case'], $newest['whole_word']);
        // What says the right words already stays: "Khaled Omar" is not made into "Khaled Omar Omar".
        $right = static fn (string $text): string => str_contains($text, $newest['to']) ? $text : (preg_replace_callback($pattern, static fn (): string => $newest['to'], $text) ?? $text);
        $left = [$newest];
        $wrong = [];
        foreach (array_slice($rules, 1) as $rule) {
            $now = ['from' => $right($rule['from']), 'to' => $right($rule['to'])] + $rule;
            if ($now['to'] !== $rule['to']) {
                $wrong[] = mb_strtolower($rule['to']);
            }
            $changesIt = ! str_contains($now['to'], $newest['to']) && preg_match(TranscriptEditor::pattern($now['from'], $now['match_case'], $now['whole_word']), $newest['to']) === 1;
            if ($now['from'] !== $now['to'] && ! $changesIt) {
                $left[] = $now;
            }
        }
        if ($left === $rules) {
            return;
        }
        $person->update(['replacements' => TextReplacements::rules($left)]);
        $person->keyterms()->get()->filter(static fn ($term): bool => in_array(mb_strtolower((string) $term->term), $wrong, true))->each->delete();
    }

    /**
     * Saves [$rule] of [$person] in front of the older ones, for the app and for the website. Two at the same moment follow each
     * other: the second one is added to the first. [$isHeard]: what it writes also goes among the person's own words.
     *
     * @param  array{from: string, to: string, match_case: bool, whole_word: bool}  $rule
     * @return string|null what put() says; null too when it isn't heard
     */
    public function learn(Client $person, array $rule, bool $isHeard): ?string
    {
        return DB::transaction(function () use ($person, $rule, $isHeard): ?string {
            $now = Client::query()->whereKey($person->getKey())->lockForUpdate()->first() ?? throw new ApiError(404, 'client_not_found', 'Project not found.');
            $now->update(['replacements' => TextReplacements::rules([$rule, ...TextReplacements::rules($now->replacements)])]);

            return $isHeard ? $this->put($now, $rule['to']) : null;
        });
    }

    /**
     * Puts [$words], what the newest correction of [$person] writes, among their own words, once. Null: it is no name, so only the
     * text is corrected.
     */
    public function put(Client $person, string $words): ?string
    {
        DB::transaction(function () use ($person, $words): void {
            $now = Client::query()->whereKey($person->getKey())->lockForUpdate()->first();
            $now === null || $this->settleOlder($now, $words);
        });
        if (! self::mayBeName($words)) {
            return null;
        }

        return $this->add($person, KeytermPolicy::sanitize([$words])[0]) === null ? self::FULL : self::LISTED;
    }

    /**
     * Puts [$name] among the own words of [$person], once. Gives the name as it stands there now, and null when no other word fits.
     * Two at the same moment follow each other: no word twice, and never one more than fit. [$inCall]: our user added it in a call,
     * so it stands near the front of what the engines are told, also when it was on the list already.
     */
    public function add(Client $person, string $name, bool $inCall = false): ?string
    {
        return DB::transaction(function () use ($person, $name, $inCall): ?string {
            Client::query()->whereKey($person->getKey())->lockForUpdate()->first();
            $known = $person->keyterms()->orderBy('id')->get();
            $mark = $inCall ? ['added_in_call_at' => now()] : [];
            $one = $known->first(static fn (ClientKeyterm $word): bool => mb_strtolower($word->term) === mb_strtolower($name));
            if ($one !== null) {
                $mark === [] || $one->setRelation('client', $person)->update($mark);

                return $one->term;
            }
            if ($known->count() >= VocabularyController::MAX_CLIENT_KEYTERMS) {
                return null;
            }

            return $person->keyterms()->create(['term' => $name, ...$mark])->term;
        });
    }
}
