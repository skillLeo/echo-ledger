<?php

declare(strict_types=1);

namespace Tests\Feature\Madad\Support;

use App\Models\CaptureSession;
use App\Models\Client;
use App\Models\Device;
use App\Models\User;
use App\Models\Workspace;
use App\Services\Workspaces\Workspaces;
use Tests\Feature\Security\Support\SecurityFixtures as Fx;

/**
 * Two people, A and B, both in workspaces 1 and 2, each with files X and Y in each of them: 8 files that must never mix.
 * Every text of a file holds a marker word made only for it (MARKFACTA1X), so a test searches for the markers of the other
 * seven. A card adds its own texts with marker(): `MARKQUOTEA1X` for the quote of a fact in the same file.
 *
 *     $two = new TwoOfEverything;
 *     $mine = $two->file('A', 1, 'X');
 *     expect(MarkerSearch::in($answer, $two->foreign('A', 1, 'X')))->toBe([]);
 */
final class TwoOfEverything
{
    public const PEOPLE = ['A', 'B'];

    public const PLACES = [1, 2];

    public const FILES = ['X', 'Y'];

    /** @var array<string, User> */
    public array $people = [];

    /** @var array<int, Workspace> */
    public array $places = [];

    /** @var array<string, Device> by person and workspace: "A1" */
    public array $devices = [];

    /** @var array<string, array{client: Client, session: CaptureSession}> by person, workspace and file: "A1X" */
    private array $files = [];

    /** @var array<string, true> every kind of marker made so far, a card's own too */
    private static array $kinds = [];

    public function __construct()
    {
        $workspaces = app(Workspaces::class);
        foreach (self::PEOPLE as $person) {
            $this->people[$person] = Fx::user(['name' => 'Person '.$person]);
        }
        foreach (self::PLACES as $place) {
            // Person A owns the first workspace, person B the second; the other one is a member.
            [$owner, $member] = $place === 1 ? [$this->people['A'], $this->people['B']] : [$this->people['B'], $this->people['A']];
            $this->places[$place] = $workspaces->createFor($owner, 'Workspace '.$place);
            $workspaces->addMember($this->places[$place], $member);
        }
        foreach (self::PEOPLE as $person) {
            foreach (self::PLACES as $place) {
                $this->devices[$person.$place] = Fx::device($this->people[$person], ['workspace_id' => $this->places[$place]->id]);
                foreach (self::FILES as $file) {
                    $this->files[$person.$place.$file] = $this->made($person, $place, $file);
                }
            }
        }
    }

    /** A marker word of [$kind] made only for this file. No separators, so no code takes it apart. */
    public static function marker(string $person, int $place, string $file, string $kind = 'FACT'): string
    {
        self::$kinds[strtoupper($kind)] = true;

        return 'MARK'.strtoupper($kind).$person.$place.$file;
    }

    /** @return array{client: Client, session: CaptureSession} */
    public function file(string $person, int $place, string $file): array
    {
        return $this->files[$person.$place.$file];
    }

    /**
     * The markers of the other seven files, by default of every kind marker() has made: ask after your texts are made.
     *
     * @param  list<string>|null  $kinds
     * @return list<string>
     */
    public function foreign(string $person, int $place, string $file, ?array $kinds = null): array
    {
        $kinds ??= array_keys(self::$kinds);
        $markers = [];
        foreach (array_keys($this->files) as $key) {
            if ($key !== $person.$place.$file) {
                foreach ($kinds as $kind) {
                    $markers[] = self::marker($key[0], (int) $key[1], $key[2], $kind);
                }
            }
        }

        return $markers;
    }

    /**
     * Every wrong mix of file, workspace and person: the ids do not belong together, so nothing may come back.
     *
     * @return list<array{client_id: string, workspace_id: int, user_id: int, mix: string}>
     */
    public function mixes(): array
    {
        $mixes = [];
        foreach ($this->files as $key => $made) {
            foreach (self::PEOPLE as $person) {
                foreach (self::PLACES as $place) {
                    if ($person.$place !== substr($key, 0, 2)) {
                        $mixes[] = ['client_id' => $made['client']->id, 'workspace_id' => $this->places[$place]->id, 'user_id' => $this->people[$person]->id,
                            'mix' => "file {$key}, workspace {$place}, person {$person}"];
                    }
                }
            }
        }

        return $mixes;
    }

    /** @return array{client: Client, session: CaptureSession} */
    private function made(string $person, int $place, string $file): array
    {
        $user = $this->people[$person];
        $workspace = $this->places[$place]->id;
        $client = Client::query()->create(['workspace_id' => $workspace, 'user_id' => $user->id, 'name' => 'Client '.self::marker($person, $place, $file, 'NAME'), 'color' => '#8B5CF6']);
        $session = Fx::session($user, $this->devices[$person.$place], ['workspace_id' => $workspace, 'client_id' => $client->id, 'title' => 'Call '.self::marker($person, $place, $file, 'TITLE')]);
        Fx::transcript($session, 'We said '.self::marker($person, $place, $file).' today.');

        return ['client' => $client, 'session' => $session];
    }
}
