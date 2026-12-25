<?php

declare(strict_types=1);

namespace App\Services\Madad;

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientContact;
use App\Models\ClientPlace;
use App\Models\Scopes\OwnerScope;
use App\Models\Scopes\WorkspaceScope;
use App\Services\CallRules;
use Illuminate\Database\Eloquent\Builder;

/**
 * Where the person of a file is (docs/MADAD_API.md, MM-05). It counts only once our user has said it. What a phone number
 * or another file of the same person says is a question for our user: it stands on their own page, and in no call pack.
 *
 * @phpstan-import-type Place from Places
 */
final class Where
{
    /** A product or a team is not in one place, so nobody is asked. */
    private const NOT_ASKED = ['project', 'team'];

    /** The calls whose numbers may say a country, when no contact has one. */
    private const CALLS = 20;

    /** @return Place|null what our user said */
    public static function of(Client $file): ?array
    {
        $answer = self::answers()->where(['client_id' => $file->id, 'user_id' => $file->user_id])->first();

        return $answer === null ? null : Places::find($answer->country, $answer->city);
    }

    /**
     * For our user's own page: where the person is, or the question for it.
     *
     * @return array{where: array<string, mixed>|null, where_guess: array<string, mixed>|null, where_ask: bool}
     */
    public static function page(Client $file): array
    {
        $place = self::of($file);
        $open = ! in_array($file->kind, self::NOT_ASKED, true) && ! self::answers()->where('client_id', $file->id)->exists();
        $other = $open ? self::otherFile($file) : null;
        // Skipped in another file of the same person: not asked again in this one either.
        $ask = $open && ($other === null || $other->country !== null);
        $guess = $ask ? self::guess($file, $other) : null;

        return [
            'where' => $place === null ? null : [...$place, ...Places::names($place)],
            'where_guess' => $guess === null ? null : [...$guess['place'], ...Places::names($guess['place']), 'from' => $guess['from']],
            'where_ask' => $ask,
        ];
    }

    /**
     * Our user says where the person is, or changes it. Null: they skip the question, or take their answer away.
     *
     * @param  Place|null  $place
     */
    public static function say(Client $file, ?array $place): void
    {
        self::answers()->updateOrCreate(['client_id' => $file->id], ['country' => $place['country'] ?? null, 'city' => $place['city'] ?? null]);
    }

    /** @return array{place: Place, from: string}|null */
    private static function guess(Client $file, ?ClientPlace $other): ?array
    {
        if ($other !== null) {
            $place = Places::find($other->country, $other->city);

            return $place === null ? null : ['place' => $place, 'from' => 'file'];
        }
        $calls = static fn () => CaptureSession::query()->withoutGlobalScopes([WorkspaceScope::class, OwnerScope::class])
            ->where(['client_id' => $file->id, 'user_id' => $file->user_id])->whereNotNull('caller_number')->latest('started_at')->limit(self::CALLS)->pluck('caller_number')->all();
        $country = self::oneCountry($file->contacts()->pluck('phone')->all()) ?? self::oneCountry($calls());

        $place = $country === null ? null : Places::find($country);

        return $place === null ? null : ['place' => $place, 'from' => 'number'];
    }

    /**
     * The country of all these numbers, when there is only one.
     *
     * @param  array<array-key, string|null>  $numbers
     */
    private static function oneCountry(array $numbers): ?string
    {
        $countries = array_unique(array_filter(array_map(Places::ofNumber(...), $numbers)));

        return count($countries) === 1 ? reset($countries) : null;
    }

    /** What our user said last in another file of theirs whose contact has the same number or address. */
    private static function otherFile(Client $file): ?ClientPlace
    {
        $here = $file->contacts()->get(['phone', 'phone_digits', 'email']);
        $digits = $here->pluck('phone_digits')->filter()->all();
        $emails = $here->pluck('email')->filter()->all();
        if ($digits === [] && $emails === []) {
            return null;
        }
        $same = ClientContact::query()->where('client_id', '!=', $file->id)
            ->where(fn (Builder $either) => $either->whereIn('phone_digits', $digits)->orWhereIn('email', $emails))
            ->whereIn('client_id', self::answers()->where(['user_id' => $file->user_id, 'workspace_id' => $file->workspace_id])->select('client_id'))
            ->get(['client_id', 'phone', 'email'])
            // The last ten digits alone can be another person's in another country.
            ->filter(fn (ClientContact $there): bool => $here->contains(fn (ClientContact $contact): bool => ($contact->email !== null && $contact->email === $there->email)
                || self::sameNumber($contact->phone, $there->phone)))
            ->pluck('client_id')->all();

        return $same === [] ? null : self::answers()->whereIn('client_id', $same)->latest('updated_at')->latest('id')->first();
    }

    private static function sameNumber(?string $one, ?string $other): bool
    {
        [$one, $other] = [CallRules::normalizeNumber($one), CallRules::normalizeNumber($other)];

        return $one !== null && $other !== null && CallRules::sameNumber($one, $other);
    }

    /** @return Builder<ClientPlace> every query names its file and its person itself, so it holds with nobody signed in */
    private static function answers(): Builder
    {
        return ClientPlace::query()->withoutGlobalScopes([WorkspaceScope::class, OwnerScope::class]);
    }
}
