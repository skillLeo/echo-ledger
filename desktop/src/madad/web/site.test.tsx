import { act } from "react";
import { afterEach, expect, it, vi } from "vitest";
import { word } from "../words";

afterEach(() => {
  vi.unstubAllGlobals();
  document.head.innerHTML = document.body.innerHTML = "";
});

it("starts from what the website wrote: asks there for the ticket, in the page's language, and leads back to its pages", async () => {
  const page = { call: "c1", ticket: "/madad/calls/c1/ticket", lang: "ur", file: { name: "Harbor Foods" }, links: { home: "https://site.example/app/sessions", recording: "https://site.example/app/sessions/c1" } };
  document.head.innerHTML = '<meta name="csrf-token" content="page-mark">';
  document.body.innerHTML = '<div id="madad-call"><p>Opening your call…</p></div>';
  document.getElementById("madad-call")!.dataset.page = JSON.stringify(page);
  const asked = vi.fn(async () => Response.json({}, { status: 404 }));
  vi.stubGlobal("fetch", asked);
  vi.stubGlobal("IS_REACT_ACT_ENVIRONMENT", true);

  await act(async () => void (await import("./site")));

  expect(asked).toHaveBeenCalledExactlyOnceWith("/madad/calls/c1/ticket", expect.objectContaining({ method: "POST", headers: expect.objectContaining({ "X-CSRF-TOKEN": "page-mark" }) }));
  await vi.waitFor(() => expect(document.body.textContent).toContain(word("web.refused", "ur")));
  expect(document.body.textContent).not.toContain("Opening your call…");
  expect(document.querySelector("a")?.getAttribute("href")).toBe(page.links.home);
});
