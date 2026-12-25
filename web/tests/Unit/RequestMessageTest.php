<?php

declare(strict_types=1);

use App\Services\Sharing\RequestMessage;

/*
 * The message a sender writes on a request link's page (docs/API.md "Request messages", since 2.0.0-cc): the server
 * keeps only the allow-listed elements and values, whatever the browser sends, and reads a plain-text copy from it.
 */

beforeEach(function () {
    $this->message = new RequestMessage;
});

describe('what the server never keeps', function () {
    it('drops scripts, event handlers and anything that runs', function (string $html, string $kept) {
        $clean = $this->message->clean($html);

        expect($clean)->toBe($kept)
            ->not->toContain('<script')->not->toContain('onerror')->not->toContain('onclick')->not->toContain('onload')
            ->not->toContain('javascript:')->not->toContain('data:')->not->toContain('style=')->not->toContain('<svg')
            ->not->toContain('<img')->not->toContain('<iframe')->not->toContain('expression(');
    })->with([
        'a script tag' => ['<p>Hi</p><script>alert(1)</script>', '<p>Hi</p>'],
        'a script in other case' => ['<ScRiPt>alert(1)</sCrIpT>ok', 'ok'],
        'a javascript: link' => ['<a href="javascript:alert(1)">click</a>', 'click'],
        'a javascript: link with spaces and case' => ['<a href="  JaVaScRiPt:alert(1)">click</a>', 'click'],
        'an entity-encoded javascript: link' => ['<a href="&#106;avascript:alert(1)">click</a>', 'click'],
        'a data: link' => ['<a href="data:text/html,&lt;script&gt;alert(1)&lt;/script&gt;">d</a>', 'd'],
        'an SVG with a script' => ['<svg><script>alert(1)</script></svg>after', 'after'],
        'an SVG with onload' => ['<svg onload="alert(1)"><a href="https://x.test">t</a></svg>after', 'after'],
        'SVG animate trick' => ['<svg><animate attributeName="href" values="javascript:alert(1)"/></svg>x', 'x'],
        'MathML trick' => ['<math><mi xlink:href="javascript:alert(1)">m</mi></math>x', 'x'],
        'pasted HTML with onerror' => ['<img src=x onerror=alert(1)><p>Pasted</p>', '<p>Pasted</p>'],
        'onclick on a paragraph' => ['<p onclick="steal()">b</p>', '<p>b</p>'],
        'a CSS expression' => ['<div style="width: expression(alert(1))">box</div>', '<p>box</p>'],
        'CSS with a javascript: url' => ['<p style="background:url(javascript:alert(1))">s</p>', '<p>s</p>'],
        'a style element' => ['<style>body{background:url(x)}</style>ok', 'ok'],
        'an iframe' => ['<iframe src="https://evil.test"></iframe>ok', 'ok'],
        'an object and embed' => ['<object data="x.swf"></object><embed src="x.swf">ok', 'ok'],
        'a form' => ['<form action="https://evil.test"><input name="p"><button>Go</button></form>ok', 'ok'],
        'a meta refresh' => ['<meta http-equiv="refresh" content="0;url=javascript:alert(1)">ok', 'ok'],
        'a comment' => ['<!-- <script>alert(1)</script> -->ok', 'ok'],
        'a template' => ['<template><script>alert(1)</script></template>ok', 'ok'],
        'a noscript' => ['<noscript><p title="</noscript><img src=x onerror=alert(1)>">x</p></noscript>ok', 'ok'],
    ]);

    it('drops every attribute but the allowed ones, and values outside the lists', function () {
        $clean = $this->message->clean('<p id="x" class="MsoNormal" dir="evil" data-x="1">a</p>'
            .'<span data-color="red" data-size="huge" style="color:#f00">b</span><span data-color="#ff0000" data-size="small">c</span>'
            .'<table><tr><td colspan="2" rowspan="99" width="9">d</td></tr></table>');

        expect($clean)->toBe('<p>a</p><span data-color="red">b</span><span data-size="small">c</span>'
            .'<table><tbody><tr><td colspan="2">d</td></tr></tbody></table>');
    });

    it('keeps a run of white space as one space, and leaves no-break spaces, tags and link addresses as they are', function () {
        $clean = $this->message->clean("<p dir=\"rtl\">a   b<br>\r\n\t c</p>\n\n<p>d&nbsp;&nbsp;e</p><p><a href=\"https://e.test/x%20%20y\">f  g</a></p>");

        expect($clean)->toBe('<p dir="rtl">a b<br> c</p> <p>d&nbsp;&nbsp;e</p><p><a href="https://e.test/x%20%20y" rel="noopener nofollow" target="_blank">f g</a></p>')
            ->and($this->message->shown($clean))->toBe($clean)
            ->and($this->message->length($clean))->toBe($this->message->length(str_replace(' ', '    ', '<p>a b<br> c</p> <p>d&nbsp;&nbsp;e</p><p>f g</p>')));
    });

    it('takes out the characters that make text read as something else, written out or as references', function (string $html) {
        expect($this->message->clean($html))->toBe('<p>invoicefdp.exe</p>');
    })->with([
        'an override' => ["<p>invoice\u{202E}fdp.exe</p>"],
        'a hex reference' => ['<p>invoice&#x202E;fdp.exe</p>'],
        'a decimal reference' => ['<p>invoice&#8238;fdp.exe</p>'],
        'an embedding' => ['<p>invoice&#x202A;fdp.exe</p>'],
        'isolates' => ["<p>invoice\u{2066}\u{2067}&#x2068;&#8297;fdp.exe</p>"],
    ]);

    it('leaves no address it dropped behind in a link, even written as references', function () {
        expect($this->message->clean('<a href="&#x6A;&#x61;&#x76;&#x61;&#x73;&#x63;&#x72;&#x69;&#x70;&#x74;:alert(1)">x</a>'))->toBe('x');
    });
});

describe('what the server keeps', function () {
    it('keeps the editor\'s formatting as it came', function () {
        $html = '<h2>Brief</h2><h3>Scope</h3><p dir="auto"><strong>bold</strong> <em>italic</em> <u>under</u> <s>strike</s>'
            .' <span data-size="large">big</span> <span data-color="teal">x</span><span data-color="purple">y</span></p>'
            .'<ul><li>one</li><li>two</li></ul><ol><li>first</li></ol><blockquote><p>quoted</p></blockquote><p>line<br>break</p>';

        expect($this->message->clean($html))->toBe('<h2>Brief</h2><h3>Scope</h3><p dir="auto"><strong>bold</strong> <em>italic</em>'
            .' <u>under</u> <s>strike</s> <span data-size="large">big</span> <span>x</span><span data-color="purple">y</span></p>'
            .'<ul><li>one</li><li>two</li></ul><ol><li>first</li></ol><blockquote><p>quoted</p></blockquote><p>line<br />break</p>');
    });

    it('keeps http, https and mailto links, opened apart and without passing on who sent the reader', function () {
        expect($this->message->clean('<a href="https://example.com/a?b=1" target="_self" rel="opener">site</a> <a href="mailto:a@example.com">mail</a>'))
            ->toBe('<a href="https://example.com/a?b=1" rel="noopener nofollow" target="_blank">site</a>'
                .' <a href="mailto:a@example.com" rel="noopener nofollow" target="_blank">mail</a>');
    });

    it('keeps Urdu right to left', function () {
        expect($this->message->clean('<p dir="rtl">آپ کی فائلیں</p>'))->toBe('<p dir="rtl">آپ کی فائلیں</p>');
    });

    it('puts the numbers of a list, the columns of a table and the bar of a quote on the side their words begin', function (string $sent, string $kept) {
        $clean = $this->message->clean($sent);

        expect($clean)->toBe($kept)
            // The same when it is stored and cleaned again to be shown.
            ->and($this->message->shown($clean))->toBe($kept)
            ->and($this->message->plainText($clean))->toBe($this->message->plainText($sent));
    })->with([
        'a list in Urdu, as the page\'s editor sends it: every item on its side, also one that begins in English' => [
            '<ol><li dir="auto"><p dir="auto">پہلا کام</p></li><li dir="auto"><p dir="auto">Homepage کا متن</p></li><li dir="auto"><p dir="auto">Logo.</p></li></ol>',
            '<ol dir="rtl"><li dir="rtl"><p dir="rtl">پہلا کام</p></li><li dir="rtl"><p dir="rtl">Homepage کا متن</p></li><li dir="rtl"><p dir="auto">Logo.</p></li></ol>'],
        'a number and a sign before the first letter' => ['<ul><li>12. - کپڑا</li></ul>', '<ul dir="rtl"><li dir="rtl">12. - کپڑا</li></ul>'],
        'a list in English with an Urdu one in it' => ['<ul><li>Colours<ul><li>نیلا</li></ul></li></ul>', '<ul><li>Colours<ul dir="rtl"><li dir="rtl">نیلا</li></ul></li></ul>'],
        'a list in Urdu with an English one in it' => ['<ul><li>رنگ<ul><li>Blue</li></ul></li></ul>', '<ul dir="rtl"><li dir="rtl">رنگ<ul dir="rtl"><li dir="rtl">Blue</li></ul></li></ul>'],
        'a list in English with an item in Urdu' => ['<ul><li dir="auto"><p dir="auto">Blue</p></li><li dir="auto"><p dir="auto">نیلا</p></li></ul>', '<ul><li dir="auto"><p dir="auto">Blue</p></li><li dir="auto"><p dir="auto">نیلا</p></li></ul>'],
        'a table and a quote in Arabic' => ['<table><tbody><tr><td dir="auto"><p dir="auto">السعر</p></td><td dir="auto"><p dir="auto">4,500</p></td></tr></tbody></table><blockquote dir="auto"><p dir="auto">نعم</p></blockquote>',
            '<table dir="rtl"><tbody><tr><td dir="rtl"><p dir="rtl">السعر</p></td><td dir="rtl"><p dir="auto">4,500</p></td></tr></tbody></table><blockquote dir="rtl"><p dir="rtl">نعم</p></blockquote>'],
        'English and numbers stay as they are' => ['<ol><li dir="auto"><p dir="auto">First</p></li></ol><ul><li>1</li></ul>', '<ol><li dir="auto"><p dir="auto">First</p></li></ol><ul><li>1</li></ul>'],
    ]);

    it('keeps a pasted page\'s headings and lines in the editor\'s shapes', function () {
        $pasted = '<h1>Title</h1><div>line one</div><div>line two</div><section><div><p>in a box</p></div></section><h5>Note</h5>'
            .'<p class="MsoNormal"><b>Word bold</b> <i>Word italic</i><o:p></o:p></p>';

        expect($this->message->clean($pasted))->toBe('<h2>Title</h2><p>line one</p><p>line two</p><p>in a box</p><h3>Note</h3>'
            .'<p><b>Word bold</b> <i>Word italic</i></p>');
    });
});

describe('the plain-text copy and the count', function () {
    it('writes a line per block, list markers, table cells and link addresses', function () {
        $clean = $this->message->clean('<h2>Brief</h2><p>See <a href="https://example.com">the site</a> or <a href="mailto:a@example.com">a@example.com</a></p>'
            .'<ul><li>one</li><li>two</li></ul><ol><li>first</li><li>second</li></ol><p></p><p>after a blank line</p>'
            .'<table><tr><th>Name</th><th>Amount</th></tr><tr><td>Rent</td><td>500</td></tr></table><blockquote><p>quoted</p></blockquote>');

        expect($this->message->plainText($clean))->toBe("Brief\nSee the site (https://example.com) or a@example.com\n- one\n- two\n1. first\n2. second\n\n"
            ."after a blank line\nName\tAmount\nRent\t500\nquoted");
    });

    it('counts characters as the page does: code points, a line break as one, no markers or addresses', function () {
        $clean = $this->message->clean('<p>Hi <a href="https://example.com">you</a></p><ul><li>ab</li></ul><p>آپ</p>');

        expect($this->message->plainText($clean, false))->toBe("Hi you\nab\nآپ")
            ->and($this->message->length($clean))->toBe(12)
            ->and($this->message->length(''))->toBe(0);
    });

    it('reads white space as a browser shows it', function () {
        expect($this->message->plainText($this->message->clean("<p>one\n   two\t three</p>")))->toBe('one two three');
    });

    it('counts the editor\'s own HTML as the page counts its document (tests/js/request-message-core.test.mjs)', function () {
        // The page test's document, as the editor writes it: list items and table cells hold paragraphs.
        $clean = $this->message->clean('<p></p><h2>Invoices</h2><p>Here are <strong>three</strong> files.</p>'
            .'<ul><li><p>March</p></li><li><p>April</p><ul><li><p>late</p></li></ul></li></ul><ol start="3"><li><p>Pay</p></li><li><p>File</p></li></ol>'
            .'<blockquote><p>As agreed</p></blockquote><table><tbody><tr><th><p>Month</p></th><th><p>Total</p></th></tr>'
            .'<tr><td><p>May</p></td><td><p>12</p></td></tr></tbody></table><p></p><p>Line one<br>line two</p><p></p><p></p>');
        $page = implode("\n", ['Invoices', 'Here are three files.', 'March', 'April', 'late', 'Pay', 'File', 'As agreed', "Month\tTotal", "May\t12", '', "Line one\nline two"]);

        expect($this->message->plainText($clean, false))->toBe($page)
            ->and($this->message->length($clean))->toBe(mb_strlen($page))
            ->and($this->message->plainText($clean))->toBe(implode("\n", ['Invoices', 'Here are three files.', '- March', '- April', '  - late', '1. Pay', '2. File',
                'As agreed', "Month\tTotal", "May\t12", '', "Line one\nline two"]));
    });

    it('puts a list item\'s marker on its words and a row\'s cells on one line when they hold paragraphs', function () {
        $list = $this->message->clean('<ul><li><p>one</p></li><li><p>two</p><p>more</p></li></ul>');
        $row = $this->message->clean('<table><tr><td><p>Rent</p></td><td><p>500</p></td><td><p>due</p><p>May</p></td></tr></table>');

        expect($this->message->plainText($list))->toBe("- one\n- two\n  more")
            ->and($this->message->length($list))->toBe(mb_strlen("one\ntwo\nmore"))
            ->and($this->message->plainText($row))->toBe("Rent\t500\tdue\nMay")
            ->and($this->message->length($row))->toBe(mb_strlen("Rent\t500\tdue\nMay"));
    });

    it('sets out each nested list item once, at most four levels in, however deep the lists go', function () {
        $levels = 1200; // four counted tags a level (ul, li, p and its end tag), under MAX_ELEMENTS
        $clean = $this->message->clean(str_repeat('<ul><li><p>x</p>', $levels).str_repeat('</li></ul>', $levels));
        $started = microtime(true);
        $lines = explode("\n", $this->message->plainText($clean));

        expect($lines)->toHaveCount($levels)
            ->and(array_slice($lines, 0, 6))->toBe(['- x', '  - x', '    - x', '      - x', '        - x', '        - x'])
            ->and(max(array_map(strlen(...), $lines)))->toBe(11)
            ->and($this->message->length($clean))->toBe(2 * $levels - 1)
            ->and(microtime(true) - $started)->toBeLessThan(10.0);
    });

    it('counts each blank line the sender left, as the page does, and shows at most one', function () {
        $clean = $this->message->clean('<p>a</p><p></p><p></p><p>b</p>');

        expect($this->message->length($clean))->toBe(5)->and($this->message->plainText($clean))->toBe("a\n\nb");
    });
});

describe('the size it reads at all', function () {
    it('reads up to 1 MB and 5,000 elements, and refuses more before reading', function () {
        expect($this->message->fits(str_repeat('a', RequestMessage::MAX_HTML_BYTES)))->toBeTrue()
            ->and($this->message->fits(str_repeat('a', RequestMessage::MAX_HTML_BYTES + 1)))->toBeFalse()
            ->and($this->message->fits(str_repeat('<b>x</b>', RequestMessage::MAX_ELEMENTS)))->toBeTrue()
            ->and($this->message->fits(str_repeat('<b>x</b>', RequestMessage::MAX_ELEMENTS + 1)))->toBeFalse();

        $this->message->clean(str_repeat('<div>', RequestMessage::MAX_ELEMENTS + 1));
    })->throws(InvalidArgumentException::class);

    it('counts the end tags that make elements as elements', function () {
        $max = RequestMessage::MAX_ELEMENTS;

        expect($this->message->fits('<div>'.str_repeat('</p>', $max)))->toBeFalse()
            ->and($this->message->fits(str_repeat('</br>', $max + 1)))->toBeFalse()
            ->and($this->message->fits(str_repeat("</P\n>", $max + 1)))->toBeFalse()
            ->and($this->message->fits(str_repeat('</p/>', $max + 1)))->toBeFalse()
            ->and($this->message->fits('<p>'.str_repeat('</b>', $max + 1)))->toBeTrue();

        $atLimit = '<div>'.str_repeat('</p>', $max - 1);
        $started = microtime(true);
        $clean = $this->message->clean($atLimit);

        expect($this->message->length($clean))->toBe(0)->and(microtime(true) - $started)->toBeLessThan(10.0);
    });

    it('refuses more tags of any kind than twice its elements', function () {
        $tags = RequestMessage::MAX_TAGS;

        expect($this->message->fits(str_repeat('<!---->', $tags + 1)))->toBeFalse()
            ->and($this->message->fits('<p>'.str_repeat('</b>', $tags)))->toBeFalse()
            ->and($this->message->fits(str_repeat('<?x>', $tags + 1)))->toBeFalse()
            ->and($this->message->fits(str_repeat('<!---->', $tags)))->toBeTrue()
            ->and($this->message->fits('a &lt; b '.str_repeat('&lt;', $tags)))->toBeTrue();
    });

    it('counts the tags a direction control would hide', function () {
        $hidden = str_repeat("<\u{202E}div>", RequestMessage::MAX_ELEMENTS + 1);

        expect($this->message->fits($hidden))->toBeFalse()
            ->and($this->message->clean(''))->toBe('')
            ->and($this->message->clean("\u{202E}"))->toBe('');

        $this->message->clean($hidden);
    })->throws(InvalidArgumentException::class);

    it('reads the deepest nesting it takes in well under the time a request has', function () {
        $deep = str_repeat('<span>', RequestMessage::MAX_ELEMENTS).'x'.str_repeat('</span>', RequestMessage::MAX_ELEMENTS);
        $started = microtime(true);
        $clean = $this->message->clean($deep);

        expect($this->message->plainText($clean))->toBe('x')->and(microtime(true) - $started)->toBeLessThan(10.0);
    });

    it('reads a flood of unclosed formatting before many blocks quickly', function () {
        $flood = '';
        for ($i = 0; $i < 2400; $i++) {
            $flood .= '<b data-i="'.$i.'">';
        }
        $flood .= str_repeat('<p>x', 2400).'<div>y</div><h1>z</h1>';
        $started = microtime(true);
        $clean = $this->message->clean($flood);

        expect($clean)->not->toContain('data-i')->not->toContain('<div')->not->toContain('<h1')
            ->and(microtime(true) - $started)->toBeLessThan(10.0);
    });

    it('shapes boxes nested thousands deep as fast as flat ones', function () {
        $started = microtime(true);
        $clean = $this->message->clean(str_repeat('<div>y<br>', 2499));

        expect(substr_count($clean, 'y'))->toBe(2499)->and($clean)->not->toContain('<div')->toEndWith('<p>y<br></p>')
            ->and(microtime(true) - $started)->toBeLessThan(10.0);
    });

    it('shows a stored message again larger than a page may send, as cleaning can make it', function () {
        // Twice the elements a page may send: each paragraph's end tag counts.
        $stored = str_repeat('<p>a</p>', intdiv(RequestMessage::MAX_STORED_ELEMENTS, 2));

        expect(fn () => $this->message->clean($stored))->toThrow(InvalidArgumentException::class)
            ->and($this->message->shown($stored))->toBe($stored)
            ->and($this->message->shown('<p>a</p><script>alert(1)</script><div>b</div>'))->toBe('<p>a</p><p>b</p>');
    });

    it('stores up to 1 MB and the stored ceiling of elements and tags once cleaned', function () {
        $max = RequestMessage::MAX_STORED_ELEMENTS;

        // HTML a page may send that cleaning doubles (each paragraph's end tag) still fits.
        expect($max)->toBeGreaterThanOrEqual(2 * RequestMessage::MAX_ELEMENTS)
            ->and($this->message->storable(str_repeat('a', RequestMessage::MAX_HTML_BYTES)))->toBeTrue()
            ->and($this->message->storable(str_repeat('a', RequestMessage::MAX_HTML_BYTES + 1)))->toBeFalse()
            ->and($this->message->storable(str_repeat('<b>x</b>', $max)))->toBeTrue()
            ->and($this->message->storable(str_repeat('<b>x</b>', $max + 1)))->toBeFalse()
            // A paragraph's end tag counts, as it does in what a page sends.
            ->and($this->message->storable(str_repeat('<p>x</p>', intdiv($max, 2))))->toBeTrue()
            ->and($this->message->storable(str_repeat('<p>x</p>', intdiv($max, 2) + 1)))->toBeFalse()
            ->and($this->message->storable(str_repeat('<!---->', RequestMessage::MAX_STORED_TAGS)))->toBeTrue()
            ->and($this->message->storable(str_repeat('<!---->', RequestMessage::MAX_STORED_TAGS + 1)))->toBeFalse();
    });

    it('shows nothing larger than a stored message may be, never a part of it', function (string $stored) {
        $this->message->shown($stored);
    })->throws(InvalidArgumentException::class)->with([
        'more than 1 MB' => fn () => '<p>'.str_repeat('a', RequestMessage::MAX_HTML_BYTES).'</p>',
        'more elements' => fn () => str_repeat('<b>x</b>', RequestMessage::MAX_STORED_ELEMENTS + 1),
        'more tags' => fn () => str_repeat('<!---->', RequestMessage::MAX_STORED_TAGS + 1),
        'elements a direction control hides' => fn () => str_repeat("<\u{202E}b>x", RequestMessage::MAX_STORED_ELEMENTS + 1),
    ]);

    it('shows the deepest stored message it keeps again in well under the time a request has', function () {
        $levels = intdiv(RequestMessage::MAX_STORED_ELEMENTS - 1, 2);
        // Lists nested as deep as they go, and a link, which has the shaped copy read once more.
        $stored = str_repeat('<ol><li dir="rtl">', $levels).'<a href="https://example.com/a" rel="noopener nofollow" target="_blank">x</a>'.str_repeat('</li></ol>', $levels);
        $started = microtime(true);

        expect($this->message->storable($stored))->toBeTrue()
            ->and($this->message->shown($stored))->toBe($stored)
            ->and(microtime(true) - $started)->toBeLessThan(10.0);
    });

    it('keeps a message longer than the sanitizer\'s own default of 20,000 characters whole', function () {
        $long = '<p>'.str_repeat('word ', 9000).'end</p>';

        expect($this->message->plainText($this->message->clean($long)))->toEndWith('word end');
    });
});
