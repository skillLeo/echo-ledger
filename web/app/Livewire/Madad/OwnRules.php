<?php

declare(strict_types=1);

namespace App\Livewire\Madad;

use App\Exceptions\ApiError;
use App\Filament\Support\PeoplePages;
use App\Services\Madad\Rules;
use App\Services\Madad\Shown\PeopleView;
use App\Services\Madad\Shown\PeopleWords;
use Illuminate\Contracts\View\View;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;
use Livewire\Attributes\Locked;
use Livewire\Component;
use SensitiveParameter;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * "Your rules" of a file on the website, through the same door as the apps (Rules). A rule is for its owner's eyes only: its
 * words, its number and its meaning stand in no page and in no state that Livewire sends along. They are the answer to one
 * press (Show, Fix, or Undo after Delete), in the browser of the person who pressed.
 *
 * @phpstan-type Answer array{done: true}|array{why: string}
 */
final class OwnRules extends Component
{
    #[Locked]
    public string $projectId = '';

    public function mount(string $projectId): void
    {
        $this->projectId = (string) PeoplePages::file($projectId)->id;
    }

    /**
     * The words of a rule and the moment they are from: the page shows and changes them only together.
     *
     * @return array{text: string, lang: string, dir: string, seen: string}
     */
    public function words(string $rule): array
    {
        $found = $this->one($rule);

        return [...PeopleView::said($found['text'], $found['language'] === 'ur-Latn' ? null : $found['language']), 'seen' => $found['updated_at']];
    }

    /**
     * What the typed words leave open, before anything is saved. `whole`: nothing is to ask.
     *
     * @return array{whole: bool, op: bool, kind: bool, says: list<string>}|array{why: string}
     */
    public function read(#[SensitiveParameter] string $text): array
    {
        return $this->tried(function (Rules $rules) use ($text): array {
            $means = $rules->readBack(self::typed(['text' => $text], saves: false));
            $asks = $means['op'] === null || $means['kind'] === null;
            $words = PeopleWords::in();

            return ['whole' => ! $asks && ! $means['which_money'] && $means['watched'] !== false, 'op' => $means['op'] !== null, 'kind' => $means['kind'] !== null, 'says' => array_values(array_filter([
                $asks ? $words->w('ruleAsk') : null, $means['which_money'] ? $words->w('ruleMoney') : null, $means['watched'] === false ? $words->w('ruleSilent') : null,
            ]))];
        }, saves: false);
    }

    /** @return Answer */
    public function add(#[SensitiveParameter] string $text, ?string $op = null, ?string $kind = null, ?string $topic = null): array
    {
        return $this->tried(function (Rules $rules) use ($text, $op, $kind, $topic): array {
            $rules->add($this->whole($rules, ['text' => $text, 'op' => $op, 'kind' => $kind, 'topic_id' => $topic]));

            return ['done' => true];
        });
    }

    /**
     * [$seen] is what the page had shown: a rule changed on another screen since then stays as it is.
     *
     * @return Answer
     */
    public function change(string $rule, string $seen, #[SensitiveParameter] string $text, ?string $op = null, ?string $kind = null): array
    {
        $old = $this->one($rule);

        return $this->tried(function (Rules $rules) use ($rule, $seen, $text, $op, $kind, $old): array {
            $typed = $this->whole($rules, ['text' => $text, 'op' => $op, 'kind' => $kind]);
            // New words about something else are no longer about the old topic.
            if ($old['topic_id'] !== null && ($typed['text'] === $old['text'] || $typed['kind'] === $old['kind'])) {
                $typed['topic_id'] = $old['topic_id'];
            }
            $rules->change($rule, $typed, Carbon::parse((string) Validator::make(['seen' => $seen], ['seen' => ['required', 'date']])->validate()['seen']));

            return ['done' => true];
        });
    }

    /**
     * Really gone; the answer is what the page needs to write it again on Undo.
     *
     * @return array{text: string, op: string, kind: string, topic: string|null}|array{why: string}
     */
    public function remove(string $rule): array
    {
        $old = $this->one($rule);

        return $this->tried(static function (Rules $rules) use ($rule, $old): array {
            $rules->remove($rule);

            return ['text' => $old['text'], 'op' => $old['op'], 'kind' => $old['kind'], 'topic' => $old['topic_id']];
        });
    }

    public function render(): View
    {
        $file = PeoplePages::file($this->projectId);

        return view('livewire.madad.own-rules', [
            'words' => PeopleWords::in(), 'name' => PeopleView::called($file->name, $file->kind),
            'rules' => array_map(static fn (array $rule): array => ['id' => $rule['id'], 'seen' => $rule['updated_at']], $this->rules()->all()),
        ]);
    }

    /** Asked anew at every press: the switch, the role and the owner may have changed since the page was opened. */
    private function rules(): Rules
    {
        return Rules::of(PeoplePages::file($this->projectId));
    }

    /** @return array<string, mixed> */
    private function one(string $rule): array
    {
        return array_column($this->rules()->all(), null, 'id')[$rule] ?? throw new NotFoundHttpException;
    }

    /**
     * The typed rule with what its words say for sure; what they leave open is what the person picked.
     *
     * @param  array<string, string|null>  $given
     * @return array{text: string, op?: string|null, kind?: string|null, topic_id?: string|null, language?: string|null}
     */
    private function whole(Rules $rules, #[SensitiveParameter] array $given): array
    {
        $typed = self::typed($given, saves: false);
        $means = $rules->readBack($typed);
        if ($means['which_money']) {
            throw new ApiError(422, 'which_money', 'Which money is it?');
        }

        return self::typed([...$typed, 'op' => $typed['op'] ?? $means['op'], 'kind' => $typed['kind'] ?? $means['kind']]);
    }

    /**
     * @param  array<string, string|null>  $given
     * @return array{text: string, op?: string|null, kind?: string|null, topic_id?: string|null, language?: string|null}
     */
    private static function typed(#[SensitiveParameter] array $given, bool $saves = true): array
    {
        /** @var array{text: string, op?: string|null, kind?: string|null, topic_id?: string|null, language?: string|null} $typed */
        $typed = Validator::make([...$given, 'text' => trim((string) $given['text'])], Rules::fields($saves))->validate();

        return $typed;
    }

    /**
     * @template T of array<string, mixed>
     *
     * @param  \Closure(Rules): T  $do
     * @return T|array{why: string}
     */
    private function tried(\Closure $do, bool $saves = true): array
    {
        $words = PeopleWords::in();
        try {
            $person = PeoplePages::mayChange();
            if (! RateLimiter::attempt('madad-own-rules:'.$person->id, (int) config('madad.MM-15a.a_minute'), static fn (): bool => true)) {
                return ['why' => $words->w('why.rate_limited')];
            }
            $answer = $do($this->rules());
        } catch (ApiError $e) {
            try {
                return ['why' => $words->w($e->apiCode() === 'which_money' ? 'ruleMoney' : 'why.'.$e->apiCode())];
            } catch (InvalidArgumentException) {
                return ['why' => $words->w('notSaved')];
            }
        } catch (ValidationException) {
            return ['why' => $words->w('notSaved')];
        }
        if ($saves) {
            $this->dispatch('own-rules-changed');
        }

        return $answer;
    }
}
