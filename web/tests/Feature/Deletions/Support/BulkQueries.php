<?php

declare(strict_types=1);

namespace Tests\Feature\Deletions\Support;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\Relation;
use PhpToken;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionMethod;
use ReflectionNamedType;

/**
 * The places in app/ that delete or change rows without a model of their own, so no model event tells of them:
 * `Client::query()->where(…)->delete()`, `$session->labels()->delete()`, `DB::table('users')->update([…])`,
 * `$workspace->members()->detach(…)` and `$user->forceFill([…])->saveQuietly()`. Read from the source, as PHP reads it.
 */
final class BulkQueries
{
    /** On a relation between two models, detach() and sync() take the row between them away. */
    private const BETWEEN = ['detach', 'sync'];

    private const DELETES = ['delete', 'forceDelete', 'truncate', ...self::BETWEEN];

    private const CHANGES = ['update', 'updateExistingPivot', 'saveQuietly', 'updateQuietly', 'deleteQuietly'];

    /** After one of these the chain holds one row as a model, whose delete is told. */
    private const ONE = ['first', 'firstOrFail', 'find', 'findOrFail', 'sole', 'setRelation'];

    /**
     * Those that delete rows of [$models], as "Services/Lists/LabelLists.php: SavedView" => how often in that file. (A
     * query kept in a variable first is not seen.)
     *
     * @param  list<class-string>  $models
     * @param  array<string, string>|null  $code  other code to read instead, by the name of its file
     * @return array<string, int>
     */
    public static function deleting(array $models, ?array $code = null): array
    {
        $names = array_combine(array_map(class_basename(...), $models), array_map(class_basename(...), $models));
        $tables = array_combine(array_map(static fn (string $model): string => (new $model)->getTable(), $models), array_keys($names));
        [$relations, $between] = self::relationsTo($models);
        $found = [];
        foreach (self::chains(self::DELETES, $code ?? self::app()) as [$file, $links]) {
            $verb = array_pop($links);
            if ($links === [] || ! end($links)['call']) {
                continue; // one row or one service in a variable
            }
            $own = str_starts_with($file, 'Models/') ? basename($file, '.php') : '';
            foreach (array_reverse($links) as ['name' => $name, 'call' => $call, 'arguments' => $arguments]) {
                if (in_array($name, self::ONE, true)) {
                    break;
                }
                $model = match (true) {
                    in_array($verb['name'], self::BETWEEN, true) => $between[$name] ?? null,
                    ! $call => $names[in_array($name, ['self', 'static'], true) ? $own : $name] ?? null,
                    $name === 'table' => $tables[trim($arguments, '\'"')] ?? null,
                    // A class's own way to the rows of the model it is given: `$this->rows(ClientFact::class)`.
                    preg_match('/^\\\\?(?:\w+\\\\)*(\w+)::class$/', $arguments, $given) === 1 => $names[$given[1]] ?? null,
                    default => $relations[$name] ?? null,
                };
                if ($model !== null) {
                    $found[] = "{$file}: {$model}";
                    break;
                }
            }
        }

        return array_count_values($found);
    }

    /**
     * Those that write one of [$columns], as "Services/Accounts/Avatars.php: avatar_version" => how often in that file.
     *
     * @param  list<string>  $columns
     * @return array<string, int>
     */
    public static function changing(array $columns): array
    {
        $found = [];
        foreach (self::chains(self::CHANGES, self::app()) as [$file, $links]) {
            // What is written stands in update([…]), and in fill([…]) or forceFill([…]) before a quiet save.
            $written = implode(' ', array_map(static fn (array $link): string => in_array($link['name'], ['update', 'updateExistingPivot', 'updateQuietly', 'fill', 'forceFill'], true) ? $link['arguments'] : '', $links));
            foreach (array_unique($columns) as $column) {
                if (preg_match('/[\'"](?:\w+\.)?'.$column.'[\'"]\s*=>/', $written) === 1) {
                    $found[] = "{$file}: {$column}";
                }
            }
        }

        return array_count_values($found);
    }

    /**
     * Each call of one of [$verbs] with what it is called on, from the first link: the name, whether it is a call, and
     * its arguments as they are written.
     *
     * @param  list<string>  $verbs
     * @param  iterable<string, string>  $code
     * @return list<array{0: string, 1: non-empty-list<array{name: string, call: bool, arguments: string}>}>
     */
    private static function chains(array $verbs, iterable $code): array
    {
        $arrows = [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON];
        $chains = [];
        foreach ($code as $file => $source) {
            $tokens = array_values(array_filter(PhpToken::tokenize($source), static fn (PhpToken $t): bool => ! $t->isIgnorable()));
            foreach ($tokens as $at => $token) {
                if (! in_array($token->text, $verbs, true) || ($tokens[$at + 1]->text ?? '') !== '(' || $at < 2 || ! $tokens[$at - 1]->is($arrows)) {
                    continue;
                }
                $links = [['name' => $token->text, 'call' => true, 'arguments' => self::inside($tokens, $at + 1, 1)[0]]];
                for ($i = $at - 2; $i >= 0; $i -= 2) {
                    [$arguments, $open] = $tokens[$i]->text === ')' ? self::inside($tokens, $i, -1) : ['', null];
                    $i = $open === null ? $i : $open - 1;
                    array_unshift($links, ['name' => ltrim((string) strrchr('\\'.($tokens[$i]->text ?? ''), '\\'), '\\'), 'call' => $open !== null, 'arguments' => $arguments]);
                    if ($i < 2 || ! $tokens[$i - 1]->is($arrows)) {
                        break;
                    }
                }
                $chains[] = [$file, $links];
            }
        }

        return $chains;
    }

    /** @return iterable<string, string> every file of app/ by its name there, with its code */
    private static function app(): iterable
    {
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(app_path(), RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            yield str_replace(app_path().'/', '', (string) $file) => (string) file_get_contents((string) $file);
        }
    }

    /**
     * What stands between the bracket at [$at] and its partner, going forwards (1) or back (-1), and where that is.
     *
     * @param  list<PhpToken>  $tokens
     * @return array{0: string, 1: int}
     */
    private static function inside(array $tokens, int $at, int $step): array
    {
        $text = [];
        for ($depth = 0, $i = $at; isset($tokens[$i]); $i += $step) {
            $depth += match ($tokens[$i]->text) {
                '(' => $step,
                ')' => -$step,
                default => 0,
            };
            if ($depth === 0) {
                break;
            }
            $text[] = $tokens[$i]->text;
        }
        array_shift($text);

        return [implode('', $step === 1 ? $text : array_reverse($text)), $i];
    }

    /**
     * The relations that give rows of [$models], the method's name => the model; and those with one of them between, as
     * Workspace::members() has a WorkspaceMember.
     *
     * @param  list<class-string>  $models
     * @return array{0: array<string, string>, 1: array<string, string>}
     */
    private static function relationsTo(array $models): array
    {
        $tables = array_combine(array_map(static fn (string $model): string => (new $model)->getTable(), $models), array_map(class_basename(...), $models));
        $relations = $between = [];
        foreach (glob(app_path('Models/*.php')) ?: [] as $file) {
            /** @var class-string<Model> $class */
            $class = 'App\\Models\\'.basename($file, '.php');
            foreach ((new ReflectionClass($class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
                $type = $method->getReturnType();
                if (! $type instanceof ReflectionNamedType || ! is_a($type->getName(), Relation::class, true) || $method->getNumberOfParameters() > 0) {
                    continue;
                }
                $relation = (new $class)->{$method->getName()}();
                $relations[$method->getName()] = $tables[$relation->getRelated()->getTable()] ?? null;
                $between[$method->getName()] = $relation instanceof BelongsToMany ? $tables[$relation->getTable()] ?? null : null;
            }
        }

        return [array_filter($relations), array_filter($between)];
    }
}
