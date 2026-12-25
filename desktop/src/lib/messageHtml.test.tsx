// The message renderer keeps only its allow-list: every trick on the review list renders inert, with its words kept
// where they are words, and the formatting the editor writes survives.
import { describe, expect, it, vi } from "vitest";
import { fireEvent, render } from "@testing-library/react";
import { messageNodes, openableLink, MAX_MESSAGE_HTML } from "./messageHtml";

const show = (html: string | null, plain: string | null = null, onLink = vi.fn()) => render(<div>{messageNodes(html, plain, onLink)}</div>).container.firstElementChild as HTMLElement;

const TRICKS = [
  "<script>alert(1)</script>",
  "<img src=x onerror=alert(1)>",
  "<svg><animate onbegin=alert(1) attributeName=x dur=1s>",
  '<a href="javascript:alert(1)">click</a>',
  '<a href="jav&#x09;ascript:alert(1)">tab</a>',
  '<a href="data:text/html,<script>alert(1)</script>">data</a>',
  "<math><mtext><table><mglyph><style><img src=x onerror=alert(1)>",
  '<noscript><p title="</noscript><img src=x onerror=alert(1)>">',
  "<style>@import 'https://evil.example/x.css';</style>",
  '<p style="background:url(javascript:alert(1))">styled</p>',
  '<p style="width: expression(alert(1))">expr</p>',
  '<iframe srcdoc="<script>alert(1)</script>"></iframe>',
  '<form action="https://evil.example"><button>go</button></form>',
  '<base href="https://evil.example/">',
  '<meta http-equiv="refresh" content="0;url=https://evil.example">',
  '<object data="x.swf"></object><embed src="x.swf">',
  '<p class="MsoNormal" style="mso-line-height-rule:exactly">Word<o:p></o:p></p>',
  '<p onclick="alert(1)" onmouseover="alert(1)">handlers</p>',
];

describe("messageNodes", () => {
  it.each(TRICKS)("renders %s inert", (html) => {
    const out = show(html).innerHTML.toLowerCase();
    for (const bad of ["<script", "<img", "<svg", "<iframe", "<form", "<base", "<meta", "<object", "<embed", "<style", "<math", "javascript:", "data:", "onerror", "onclick", "onbegin", "onmouseover", "style=", "expression(", "srcdoc", "mso-", "class=\"msonormal"]) {
      expect(out).not.toContain(bad);
    }
  });

  it("keeps the editor's formatting, sizes, colours, lists, quotes, tables and right-to-left blocks", () => {
    const html = '<h2>Brief</h2><p>Need <strong>bold</strong>, <em>italic</em>, <u>under</u>, <s>gone</s> and <span data-size="large">big</span> <span data-color="red">red</span>.</p>'
      + '<ul><li>one</li></ul><ol><li>two</li></ol><blockquote>quoted</blockquote>'
      + '<table><tbody><tr><td colspan="2">cell</td><td rowspan="999">tall</td></tr></tbody></table><p dir="rtl">اردو</p><p>x<br>y</p>';
    const box = show(html);
    expect(box.querySelector("h2")?.textContent).toBe("Brief");
    expect(box.querySelector("strong")?.textContent).toBe("bold");
    expect(box.querySelector("em")?.textContent).toBe("italic");
    expect(box.querySelector("u")?.textContent).toBe("under");
    expect(box.querySelector("s")?.textContent).toBe("gone");
    expect(box.querySelector(".msg-size-large")?.textContent).toBe("big");
    expect(box.querySelector(".msg-colour.el-label--red")?.textContent).toBe("red");
    expect(box.querySelectorAll("li")).toHaveLength(2);
    expect(box.querySelector("blockquote")?.textContent).toBe("quoted");
    expect(box.querySelector("td")?.getAttribute("colspan")).toBe("2");
    expect(box.querySelectorAll("td")[1].hasAttribute("rowspan")).toBe(false);
    expect(box.querySelector('p[dir="rtl"]')?.textContent).toBe("اردو");
    expect(box.querySelector("h2")?.getAttribute("dir")).toBe("auto");
    // A list and a table take their own direction too, so their indent and bullets sit on their words' side.
    expect(["ul", "ol", "table"].map((tag) => box.querySelector(tag)?.getAttribute("dir") ?? "none")).toEqual(["auto", "auto", "auto"]);
    expect(box.querySelector("br")).not.toBeNull();
  });

  it("draws each colour a sender may pick as the data colour of that name: purple is purple, gray the grey preset", () => {
    const box = show('<p><span data-color="purple">violet words</span> <span data-color="gray">quiet words</span></p>');
    const [purple, gray] = box.querySelectorAll("span");
    expect(purple.className).toBe("msg-colour el-label--purple");
    expect(gray.className).toBe("msg-colour el-label--grey");
  });

  it("drops sizes, colours and directions that are not on the list", () => {
    const box = show('<p dir="sideways"><span data-size="huge" data-color="#ff0000" class="x" id="y">words</span> <span data-color="orange">old</span></p>');
    expect(box.innerHTML).not.toMatch(/huge|ff0000|class="x"|id="y"|sideways|orange|class=/);
    expect(box.textContent).toBe("words old");
  });

  it("maps b, i, del and h1 onto the kept tags, and keeps an unknown tag's words without it", () => {
    const box = show("<h1>Top</h1><p><b>b</b><i>i</i><del>d</del><marquee>moving</marquee></p>");
    expect(box.querySelector("h2")?.textContent).toBe("Top");
    expect(box.querySelector("strong")?.textContent).toBe("b");
    expect(box.querySelector("em")?.textContent).toBe("i");
    expect(box.querySelector("s")?.textContent).toBe("d");
    expect(box.querySelector("marquee")).toBeNull();
    expect(box.textContent).toContain("moving");
  });

  it("opens only http, https and mailto links, through the app, with nothing the webview could follow", () => {
    const onLink = vi.fn();
    const box = show('<p><a href="https://example.com/a" target="_top">site</a> <a href="mailto:a@example.com">mail</a> <a href="ftp://x">ftp</a> <a href="/rel">rel</a></p>', null, onLink);
    expect(box.querySelector("a, [href], [target]")).toBeNull();
    const links = box.querySelectorAll('[role="link"]');
    expect(links).toHaveLength(2);
    expect(links[0].getAttribute("tabindex")).toBe("0");
    const click = new MouseEvent("click", { bubbles: true, cancelable: true });
    links[0].dispatchEvent(click);
    expect(click.defaultPrevented).toBe(true);
    fireEvent.keyDown(links[1], { key: "Enter" });
    fireEvent.keyDown(links[1], { key: "a" });
    expect(onLink.mock.calls).toEqual([["https://example.com/a"], ["mailto:a@example.com"]]);
    expect(box.textContent).toContain("ftp");
    expect(box.textContent).toContain("rel");
  });

  it("falls back to the plain text when the HTML is missing, too long or keeps no words", () => {
    expect(show(null, "First\n\nSecond").querySelectorAll("p")).toHaveLength(2);
    expect(show("x".repeat(MAX_MESSAGE_HTML + 1), "Short copy").textContent).toBe("Short copy");
    expect(show("<script>only()</script>", "The words").textContent).toBe("The words");
    expect(show(null, null).textContent).toBe("");
  });

  it("keeps the plain text's line breaks: a list is a line for each item", () => {
    const paragraphs = show(null, "What I need:\n- the size\n- the colour\n\nThank you").querySelectorAll("p");
    expect([...paragraphs].map((p) => p.innerHTML)).toEqual(["What I need:<br>- the size<br>- the colour", "Thank you"]);
  });

  it("stops walking very deep nesting and keeps its words", () => {
    const deep = "<blockquote>".repeat(200) + "bottom" + "</blockquote>".repeat(200);
    const box = show(deep);
    expect(box.textContent).toBe("bottom");
    expect(box.querySelectorAll("blockquote").length).toBeLessThan(30);
  });
});

describe("openableLink", () => {
  it.each([
    ["https://example.com", "https://example.com/"],
    ["http://example.com/x?y=1", "http://example.com/x?y=1"],
    ["mailto:a@example.com", "mailto:a@example.com"],
    [" javascript:alert(1)", null],
    ["JAVASCRIPT:alert(1)", null],
    ["data:text/html,x", null],
    ["file:///etc/passwd", null],
    ["/relative", null],
    ["https://bank.example@evil.example/", null],
    ["https://user:pass@example.com/", null],
    ["mailto:", null],
    ["", null],
    [null, null],
  ])("%s → %s", (href, want) => {
    expect(openableLink(href)).toBe(want);
  });
});
