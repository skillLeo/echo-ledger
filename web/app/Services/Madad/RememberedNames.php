<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Http\Controllers\Api\VocabularyController;
use App\Models\Client;
use App\Models\User;
use App\Services\InterfaceFlags;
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

    /** Puts [$words] among [$person]'s own words, once. Null: it is no name, so only the text is corrected. */
    public function put(Client $person, string $words): ?string
    {
        if (! self::mayBeName($words)) {
            return null;
        }
        $name = KeytermPolicy::sanitize([$words])[0];

        return DB::transaction(function () use ($person, $name): string {
            // Two answers at the same moment follow each other: no word twice, and never one more than fit.
            Client::query()->whereKey($person->getKey())->lockForUpdate()->first();
            $known = $person->keytermList();
            if (in_array(mb_strtolower($name), array_map(mb_strtolower(...), $known), true)) {
                return self::LISTED;
            }
            if (count($known) >= VocabularyController::MAX_CLIENT_KEYTERMS) {
                return self::FULL;
            }
            $person->keyterms()->create(['term' => $name]);

            return self::LISTED;
        });
    }
}
