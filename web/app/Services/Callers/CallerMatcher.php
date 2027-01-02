<?php

declare(strict_types=1);

namespace App\Services\Callers;

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\ClientContact;
use App\Stt\LanguageChoice;
use App\Support\PhoneNumber;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;

/**
 * Caller names (since v1.2): the person a recording was with, as the device saw them (WhatsApp's call notification,
 * a meeting window's title, the phone's contacts for a SIM call, the calendar), matched to a client contact by phone
 * number, then by name (a contact's or the client's own). A match files the recording under the client and, when the
 * recording has no language yet, gives it the contact's language. The title becomes "Call with <name>" (a meeting's
 * window or calendar title is used as it is).
 */
final class CallerMatcher
{
    /** Where a caller's name came from. */
    public const SOURCES = ['whatsapp_notification', 'window_title', 'calendar', 'contacts', 'phone', 'manual'];

    /** @return array<string, list<mixed>> validation rules of the optional `caller` object on create and finish */
    public static function rules(): array
    {
        return [
            'caller' => ['sometimes', 'nullable', 'array'],
            'caller.name' => ['nullable', 'string', 'max:120'],
            'caller.number' => ['nullable', 'string', 'max:40'],
            'caller.source' => ['nullable', 'string', 'in:'.implode(',', self::SOURCES)],
        ];
    }

    /**
     * What a contact's number is found by (`client_contacts.phone_digits`; null without at least 6 digits): the last 10
     * digits inside its country, so the local and the international form of a number have the same.
     */
    public static function digits(?string $phone): ?string
    {
        return PhoneNumber::read($phone)?->key;
    }

    /** A name for comparing: lower case, single spaces, without emoji or symbols around it. */
    public static function normalName(?string $name): string
    {
        $name = (string) preg_replace('/[^\p{L}\p{N}\s.\'-]+/u', ' ', (string) $name);

        return mb_strtolower(trim((string) preg_replace('/\s+/u', ' ', $name)));
    }

    /** A caller name worth keeping: trimmed, without control characters, not just digits or a placeholder. */
    public static function cleanName(?string $name): ?string
    {
        $name = trim((string) preg_replace('/[\p{C}]+/u', '', (string) $name));
        $name = mb_substr((string) preg_replace('/\s+/u', ' ', $name), 0, 120);
        if ($name === '' || preg_match('/^[\d\s+()-]+$/', $name) === 1 || in_array(mb_strtolower($name), ['unknown', 'private number', 'whatsapp'], true)) {
            return null;
        }

        return $name;
    }

    /**
     * The contact (and its client) the caller is, or only the client when the name is the client's own name. Since
     * v1.5 only among the projects of the person whose recording it is.
     *
     * @return array{contact: ClientContact|null, client: Client|null}
     */
    public function match(int $workspaceId, ?string $name, ?string $number, ?int $userId = null): array
    {
        $clients = Client::acrossPeople()->where('workspace_id', $workspaceId)->when($userId !== null, fn ($q) => $q->where('user_id', $userId));
        $called = PhoneNumber::read($number);
        $contact = $called === null ? null : self::meant($called, self::withNumber($called, (clone $clients)->select('id')));
        if ($contact !== null) {
            return ['contact' => $contact, 'client' => $contact->client];
        }
        // Since v1.5 a contact rule can name an email: a caller seen by an address (a calendar guest) matches it.
        $email = collect([$number, $name])->map(fn (?string $v): string => mb_strtolower(trim((string) $v)))
            ->first(fn (string $v): bool => filter_var($v, FILTER_VALIDATE_EMAIL) !== false);
        if ($email !== null) {
            $contact = ClientContact::query()->whereRaw('LOWER(email) = ?', [$email])->whereIn('client_id', (clone $clients)->select('id'))->oldest('id')->first();
            if ($contact !== null) {
                return ['contact' => $contact, 'client' => $contact->client];
            }
        }
        $wanted = self::normalName($name);
        if ($wanted === '') {
            return ['contact' => null, 'client' => null];
        }
        foreach (ClientContact::query()->whereIn('client_id', (clone $clients)->select('id'))->with('client')->get() as $contact) {
            if (self::normalName($contact->name) === $wanted) {
                return ['contact' => $contact, 'client' => $contact->client];
            }
        }
        foreach ((clone $clients)->get() as $client) {
            if (self::normalName($client->name) === $wanted) {
                return ['contact' => null, 'client' => $client];
            }
        }

        return ['contact' => null, 'client' => null];
    }

    /**
     * The contacts of these projects whose number can be this one, the oldest first.
     *
     * @param  Builder<Client>|list<string>  $clients  the projects' ids
     * @return Collection<int, ClientContact>
     */
    public static function withNumber(PhoneNumber $number, Builder|array $clients): Collection
    {
        return ClientContact::query()->with('client')->whereIn('phone_digits', $number->keys())->whereIn('client_id', $clients)->oldest('id')->get()
            ->filter(fn (ClientContact $c): bool => PhoneNumber::read($c->phone)?->same($number) === true)->values();
    }

    /**
     * The contact a number means: the one written exactly so first, else the oldest. A local number that contacts of two
     * countries can have (050 123 4567 is one in Saudi Arabia and one in the Emirates) means neither: no guess.
     *
     * @param  Collection<int, ClientContact>  $contacts  those whose number can be this one
     */
    private static function meant(PhoneNumber $number, Collection $contacts): ?ClientContact
    {
        $written = $contacts->first(fn (ClientContact $c): bool => PhoneNumber::read($c->phone)?->written() === $number->written());
        $countries = $contacts->map(fn (ClientContact $c): ?string => PhoneNumber::read($c->phone)?->country)->filter()->unique();

        return $written ?? ($countries->count() > 1 ? null : $contacts->first());
    }

    /**
     * Stores the caller on the recording; a match files it under the client (when the device chose none) and gives
     * it the contact's language (when the recording has none).
     *
     * @param  array<string, mixed>|null  $caller  the validated `caller` object of a create or finish body
     * @param  bool  $files  false: a person picked no project for it, so it stays in none; who called is stored all the same
     */
    public function apply(CaptureSession $session, ?array $caller, bool $files = true): void
    {
        if ($caller === null) {
            return;
        }
        $name = self::cleanName(is_string($caller['name'] ?? null) ? $caller['name'] : null);
        $number = isset($caller['number']) && is_string($caller['number']) && trim($caller['number']) !== '' ? mb_substr(trim($caller['number']), 0, 40) : null;
        if ($name === null && $number === null) {
            return;
        }
        $match = $this->match($session->workspace_id, $name, $number, $session->user_id);
        $session->forceFill([
            'caller_name' => $name ?? $match['contact']?->name,
            'caller_number' => $number,
            'caller_source' => is_string($caller['source'] ?? null) && in_array($caller['source'], self::SOURCES, true) ? $caller['source'] : null,
        ]);
        if ($files && $session->client_id === null && $match['client'] !== null) {
            $session->client_id = $match['client']->id;
            $session->filed_by = CaptureSession::FILED_BY_CONTACT;
        }
        // Since v1.4 the far side of a call is the person, not "Client" (a meeting title names no one; a name the
        // person already gave the speaker stays).
        $person = $session->caller_name !== null && ! in_array($session->caller_source, ['window_title', 'calendar'], true);
        if ($person && ! isset(($session->speaker_names ?? [])['Client'])) {
            $session->speaker_names = [...($session->speaker_names ?? []), 'Client' => $session->caller_name];
        }
        // The contact's own language (the client's language already applies when the transcript is made).
        if ($session->language === null && ($language = LanguageChoice::normalize($match['contact']?->language)) !== null) {
            $session->language = $language;
        }
        $session->save();
    }

    /**
     * A recording with a person's name (not a meeting title) moved into a client folder teaches the client that
     * contact, so that person's next call is filed there by itself. Nothing happens when the caller already matches.
     */
    public function learn(CaptureSession $session): ?ClientContact
    {
        if ($session->client_id === null || $session->caller_name === null || in_array($session->caller_source, ['window_title', 'calendar'], true)) {
            return null;
        }
        $match = $this->match($session->workspace_id, $session->caller_name, $session->caller_number, $session->user_id);
        if ($match['client'] !== null) {
            return null;
        }

        return ClientContact::query()->create(['client_id' => $session->client_id, 'name' => $session->caller_name, 'phone' => $session->caller_number]);
    }
}
