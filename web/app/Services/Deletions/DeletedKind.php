<?php

declare(strict_types=1);

namespace App\Services\Deletions;

use Closure;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Event;

/**
 * One kind of thing that can go (DeletedKinds holds them all): the model its id belongs to, what tells that one went, and
 * what a restored copy needs then. Most are one of two: deleted(), whose row goes, and ended(), whose row stays and says when
 * it ended or was taken back.
 */
final readonly class DeletedKind
{
    /**
     * @param  class-string<Model>  $model  its ids are numbers or text (ULIDs); the list holds every id as text
     * @param  DeletedStep|null  $back  what the copy needs when it is there again or was called off; null: only that the earlier line no longer counts
     * @param  string|null  $group  kinds that say one thing about the same row (in Trash, then gone): only the last line of them counts
     * @param  bool  $gone  nothing of it is left afterwards, so one that is in the running site's database again was brought back by hand
     * @param  bool  $onDelete  the model's own delete tells it
     * @param  list<string>  $columns  a change of one of these tells it. None, and not $onDelete: the code that does it writes the line itself (DeletionList::note())
     * @param  Closure|null  $lost  given the row, just changed: whether the change took something away; null: the column is a time, empty again when it was called off
     */
    public function __construct(
        public string $key,
        public string $model,
        public DeletedStep $went,
        public ?DeletedStep $back = null,
        public ?string $group = null,
        public bool $gone = false,
        private bool $onDelete = false,
        public array $columns = [],
        private ?Closure $lost = null,
    ) {}

    /**
     * Something people delete: when its row goes, that is the end of it (a soft delete too: its words and files are gone by
     * then).
     *
     * @param  class-string<Model>  $model
     * @param  string  $label  as the command counts them: "contacts"
     * @param  Closure|null  $delete  given the row and the line: the app's own way to delete one; null: the row's own delete is all of it
     * @param  Closure|null  $due  given the row and the line: whether a row that is there still has to go; null: always
     */
    public static function deleted(string $key, string $model, string $label, ?Closure $delete = null, ?Closure $due = null, ?string $group = null): self
    {
        return new self($key, $model, new DeletedStep($label, $due ?? static fn (): bool => true, $delete ?? static function (Model $row): void {
            $row->delete();
        }), group: $group, gone: true, onDelete: true);
    }

    /**
     * Something that ends or is taken back, and whose row stays: a time in [$column] says so.
     *
     * @param  class-string<Model>  $model
     * @param  string  $label  as the command counts them: "share links switched off"
     * @param  Closure|null  $end  given the row and the line: the app's own way to end one; null: that time is all of it
     */
    public static function ended(string $key, string $model, string $column, string $label, ?Closure $end = null): self
    {
        return new self($key, $model, new DeletedStep($label, static fn (Model $row): bool => $row->getAttribute($column) === null,
            $end ?? static function (Model $row, DeletionLine $line) use ($column): void {
                $row->forceFill([$column => Carbon::createFromTimestamp($line->at)])->save();
            }), columns: [$column]);
    }

    /** Writes a line whenever the model tells that one went. By the model's name: a request that deletes nothing loads none. */
    public function listen(): void
    {
        if ($this->onDelete) {
            Event::listen('eloquent.deleted: '.$this->model, fn (Model $row) => DeletionList::note($this->key, $row));
        }
        if ($this->columns !== []) {
            Event::listen('eloquent.updated: '.$this->model, function (Model $row): void {
                if ($row->wasChanged($this->columns) && ($this->lost === null || ($this->lost)($row))) {
                    DeletionList::note($this->key, $row, back: $this->lost === null && $row->getAttribute($this->columns[0]) === null);
                }
            });
        }
    }

    public function step(DeletionLine $line): ?DeletedStep
    {
        return $line->back ? $this->back : $this->went;
    }
}
