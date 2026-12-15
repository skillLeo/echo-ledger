<?php

declare(strict_types=1);

/*
 * FIX-09: Alpine runs a handler (x-on:…, @…) and x-init / x-effect as an expression, so one that starts with a
 * statement Alpine does not wrap (try, for, while, switch, throw, do, var, return; it wraps only if, let and const)
 * fails as the page loads ("Unexpected token 'try'") and its control does nothing. Such a handler runs inside a
 * function instead: (async () => { try { … } catch (e) { … } })().
 */

/** A handler, x-init or x-effect whose value starts with such a statement. */
const ALPINE_STATEMENT = '/(?:(?:x-on:|@)[a-z][\w.:-]*|x-init|x-effect)="\s*(try|for|while|switch|throw|do|var|return)\b/i';

it('reads a statement at the start of a handler, x-init and x-effect, and nothing else', function () {
    foreach (['x-on:click="try { a() } catch (e) {}"', '@submit.prevent="for (const f of fs) send(f)"', 'x-init="var open = false"', 'x-effect="return go()"'] as $bad) {
        expect(preg_match(ALPINE_STATEMENT, $bad))->toBe(1, $bad);
    }
    foreach (['x-on:click="(async () => { try { a() } catch (e) {} })()"', 'x-init="doSomething()"', 'x-init="if (a) b()"', '@click="forEach(x)"', 'x-data="{ return: 1 }"'] as $fine) {
        expect(preg_match(ALPINE_STATEMENT, $fine))->toBe(0, $fine);
    }
});

it('has no Alpine handler that starts with a statement Alpine cannot run as an expression', function () {
    $bad = [];
    $views = new RecursiveIteratorIterator(new RecursiveDirectoryIterator(resource_path('views'), FilesystemIterator::SKIP_DOTS));
    foreach ($views as $file) {
        if (! str_ends_with($file->getFilename(), '.blade.php')) {
            continue;
        }
        $html = (string) file_get_contents($file->getPathname());
        preg_match_all(ALPINE_STATEMENT, $html, $found, PREG_OFFSET_CAPTURE);
        foreach ($found[0] as [$text, $at]) {
            $bad[] = str_replace(resource_path('views').'/', '', $file->getPathname()).':'.(substr_count(substr($html, 0, $at), "\n") + 1).' '.trim($text);
        }
    }

    expect($bad)->toBe([]);
});
