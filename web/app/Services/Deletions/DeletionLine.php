<?php

declare(strict_types=1);

namespace App\Services\Deletions;

/**
 * One line of the list of deletions (DeletionList): what kind of thing, its id (text, whether the database counts them or
 * they are ULIDs), when its row was made and when it went, in Unix seconds. [$back] says the opposite: it is there again
 * or was called off (a recording out of Trash, an account kept), so an earlier line about it no longer counts.
 */
final readonly class DeletionLine
{
    public function __construct(
        public string $kind,
        public string $id,
        public ?int $made,
        public int $at,
        public bool $back = false,
    ) {}

    public function json(): string
    {
        return json_encode(['kind' => $this->kind, 'id' => $this->id, 'made' => $this->made, 'at' => $this->at]
            + ($this->back ? ['back' => true] : []), JSON_THROW_ON_ERROR);
    }

    /** The line [$json] holds; null when it is not a whole one (a crash cut it off, or the file was damaged). */
    public static function parse(string $json): ?self
    {
        $data = json_decode($json, true);
        if (! is_array($data)) {
            return null;
        }
        [$kind, $id, $made, $at] = [$data['kind'] ?? null, $data['id'] ?? null, $data['made'] ?? null, $data['at'] ?? null];
        if (! is_string($kind) || preg_match('/^[a-z_]{2,40}$/', $kind) !== 1 || ! is_string($id) || preg_match('/^[0-9A-Za-z-]{1,40}$/', $id) !== 1
            || ! is_int($at) || ($made !== null && ! is_int($made))) {
            return null;
        }

        return new self($kind, $id, $made, $at, ($data['back'] ?? false) === true);
    }
}
