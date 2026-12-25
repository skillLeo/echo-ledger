<?php

declare(strict_types=1);

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * A row of one project's facts (topics, facts, rules, agreements). Its workspace and person are always the project's
 * own (the maker's), filled from the project and never another one; every row it points to (a topic, a recording, a
 * transcript, a file, another fact) is of the same project and maker; and it never moves to another project. Code
 * without a signed-in person (a queue job, the relay) can therefore trust `client_id` and `user_id` alone.
 *
 * Listed before BelongsToWorkspace, so the workspace comes from the project, not from whoever is signed in. Writes go
 * through the model: a query-builder update skips these checks. They read with a lock, the one the foreign keys take
 * anyway: a plain read in a transaction that began earlier does not see a row somebody else made since.
 */
trait BelongsToClient
{
    public static function bootBelongsToClient(): void
    {
        static::creating(function (Model $model): void {
            $project = $model->getConnection()->table('clients')->where('id', $model->getAttribute('client_id'))->sharedLock()->first(['workspace_id', 'user_id']);
            if ($project === null) {
                throw new LogicException(class_basename($model).' needs its project.');
            }
            foreach (['workspace_id', 'user_id'] as $key) {
                $given = $model->getAttribute($key);
                if ($given !== null && (int) $given !== (int) $project->{$key}) {
                    throw new LogicException(class_basename($model).' belongs to the workspace and the maker of its project.');
                }
                $model->setAttribute($key, (int) $project->{$key});
            }
            self::assertLinksInProject($model, changedOnly: false);
        });

        static::updating(function (Model $model): void {
            if ($model->isDirty(['client_id', 'workspace_id', 'user_id'])) {
                throw new LogicException(class_basename($model).' never moves to another project.');
            }
            self::assertLinksInProject($model, changedOnly: true);
        });
    }

    /**
     * The rows this one may point to, each of the same project: foreign key => [table, [their column => our column]].
     *
     * @return array<string, array{0: string, 1: array<string, string>}>
     */
    protected static function projectLinks(): array
    {
        return [];
    }

    private static function assertLinksInProject(Model $model, bool $changedOnly): void
    {
        foreach (static::projectLinks() as $key => [$table, $match]) {
            $id = $model->getAttribute($key);
            if ($id === null || ($changedOnly && ! $model->isDirty($key))) {
                continue;
            }
            $query = $model->getConnection()->table($table)->where('id', $id);
            foreach ($match as $theirs => $ours) {
                $query->where($theirs, $model->getAttribute($ours));
            }
            if ($query->sharedLock()->value('id') === null) {
                throw new LogicException(class_basename($model)." {$key} must be of the same project.");
            }
        }
    }
}
