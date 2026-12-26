<?php

declare(strict_types=1);

use App\Models\ClientAgreementLink;
use App\Services\Madad\Agreed\PageFields;
use App\Services\Madad\Agreed\PageMoney;
use Illuminate\Testing\TestResponse;

require_once __DIR__.'/page_browser.php';

/*
| The owner's side of a page after a call (docs/MADAD_API.md, AG-09): what the browser of its owner, who is signed in, sends when they
| press a button. It reads the forms as they stand on the page, so what is missing there is missing in the press too.
*/

/** Opens the answer to the page of [$w] as its owner. */
function answerGet(array $w, string $query = ''): TestResponse
{
    return test()->actingAs($w['user'])->get("/madad/pages/{$w['page']}/answer{$query}");
}

/** The fields of the form of the button `do`=[$do] on [$page] as they stand there, with [$typed] in them. */
function answerForm(TestResponse $page, string $do, array $typed = []): array
{
    $button = pageButton($page, 'do', $do);
    $form = $button->closest('form');
    $sent = [];
    foreach ($form->querySelectorAll('input, textarea, select') as $field) {
        $name = (string) $field->getAttribute('name');
        $kind = $field->getAttribute('type') ?? 'text';
        if ($name === '' || (in_array($kind, ['radio', 'checkbox'], true) && ! $field->hasAttribute('checked'))) {
            continue;
        }
        $sent[] = rawurlencode($name).'='.rawurlencode(match (strtolower($field->tagName)) {
            'textarea' => (string) $field->textContent,
            'select' => ($field->querySelector('option[selected]') ?? $field->querySelector('option'))?->getAttribute('value') ?? '',
            default => $field->getAttribute('value') ?? '',
        });
    }
    foreach ($typed as $name => $value) {
        $kinds = $form->querySelectorAll('[name="'.$name.'"]');
        expect($kinds->length)->toBeGreaterThan(0, "There is no field {$name}.");
        if ($kinds->item(0)->getAttribute('type') === 'radio') {
            expect($form->querySelector('[name="'.$name.'"][value="'.$value.'"]'))->not->toBeNull("{$name} has no {$value}.");
        }
        $sent[] = rawurlencode($name).'='.rawurlencode($value);
    }
    parse_str(implode('&', $sent), $fields);

    return ['do' => $do] + $fields;
}

/** Presses `do`=[$do] on [$page], and goes where it leads. */
function answerPress(array $w, TestResponse $page, string $do, array $typed = []): TestResponse
{
    $after = answerSend($w, answerForm($page, $do, $typed), (string) pageButton($page, 'do', $do)->closest('form')->getAttribute('action'));

    return $after->isRedirect() ? test()->actingAs($w['user'])->get((string) $after->headers->get('Location')) : $after;
}

/** @param  array<string, mixed>  $fields */
function answerSend(array $w, array $fields, string $address = ''): TestResponse
{
    return test()->actingAs($w['user'])->post($address === '' ? "/madad/pages/{$w['page']}/answer" : $address, $fields);
}

/** @return list<string> the ids of the changes that wait on [$page], in their order */
function answerIds(TestResponse $page): array
{
    $ids = [];
    foreach (pageDocument($page)->querySelectorAll('input[type="radio"][value="accept"]') as $radio) {
        $ids[] = preg_replace('/^a\[(.+)\]$/', '$1', (string) $radio->getAttribute('name'));
    }

    return $ids;
}

/**
 * Asks for the changes of a story on the page of [$token], line by line through its sheets, and sends them.
 *
 * @param  array<string, mixed>  $body  the page
 * @param  array<string, mixed>  $step  as in agreed_page.json
 */
function answerAsks(string $token, array $body, array $step): TestResponse
{
    $numbers = array_flip(array_column($body['points'], 'id'));
    $list = pageTap($token, pageGet($token)->assertOk(), 'step', 'change')->assertOk();
    foreach ($step['picks'] ?? [] as $line => $value) {
        $offered = array_search($value, $body['points'][$numbers[$line]]['offered'], false);
        $sheet = pageTap($token, $list, 'do', 'line:'.$numbers[$line])->assertOk();
        $list = pageTap($token, $sheet, 'do', 'put:'.$numbers[$line], ['f[offer]' => (string) $offered])->assertOk();
    }
    // One that depends on another is asked for after it, as on the screen.
    $changes = $step['changes'];
    usort($changes, static fn (array $one, array $other): int => count($one['only_if'] ?? []) <=> count($other['only_if'] ?? []));
    $ids = [];
    foreach ($changes as $change) {
        $value = $change['value'] ?? $change['line']['value'] ?? [];
        $typed = ['f[why]' => $change['why']];
        foreach (['date', 'time', 'percent'] as $part) {
            $typed += isset($value[$part]) ? ["f[{$part}]" => (string) $value[$part]] : [];
        }
        $typed += isset($value['money']) ? ['f[money]' => PageFields::amount($value['money'], $value['unit'])] : [];
        if (isset($change['only_if'])) {
            $typed['f[only_if][]'] = array_map(static fn (string $id): string => $ids[$id], $change['only_if']);
        }
        if ($change['kind'] === 'add') {
            $sheet = pageTap($token, $list, 'do', 'new')->assertOk();
            $typed += ['f[group]' => $change['line']['group'], 'f[text]' => $change['line']['text']['en'], 'f[who]' => $change['line']['who'] ?? ''];
            $list = pageTap($token, $sheet, 'do', 'put:', $typed)->assertOk();
        } else {
            $line = $numbers[$change['line']];
            $sheet = pageTap($token, $list, 'do', "line:{$line}")->assertOk();
            if (isset($body['points'][$line]['offered'])) {
                $typed['f[offer]'] = 'other';
            }
            // Of a part of the price one field is enough, and the other one is emptied by hand.
            if (isset($value['money']) && pageDocument($sheet)->querySelector('[name="f[percent]"]') !== null) {
                $typed['f[percent]'] = '';
            }
            $list = pageTap($token, $sheet, 'do', $change['kind'] === 'remove' ? "out:{$line}" : "put:{$line}", $typed);
            if ($list->status() !== 200) {
                return $list;
            }
        }
        $sent = json_decode((string) pageDocument($list)->querySelector('#edit input[name="changes"]')?->getAttribute('value'), true);
        $ids[$change['id']] = array_last($sent)['id'];
    }

    return pageTap($token, $list, 'answer', 'changes', ['name' => $step['name']]);
}

/** The line of a change of a story, by the line of the page or the words of the new one: the browser does not know the ids of the table. */
function answerLineOf(array $change): string
{
    return is_array($change['line']) ? '+'.$change['line']['text']['en'] : $change['line'];
}

/** Whether the link of [$person] still opens. */
function answerLinkIsOpen(array $w, string $person = 'james'): bool
{
    return ClientAgreementLink::acrossPeople()->where(['agreement_id' => $w['page'], 'person' => $person])->whereNull('withdrawn_at')->exists();
}

/** "4,500 SAR" */
function answerMoney(int $coins): string
{
    return PageMoney::write($coins, 'SAR', 'en');
}
