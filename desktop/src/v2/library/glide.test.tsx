// The hand-over's movement (Glide.tsx): when the files in the queue change, a row that stands elsewhere goes there from
// where it was; the file goes from its row in the queue to its row in the list. Nothing else ever moves.
import { useRef } from "react";
import { afterEach, beforeEach, describe, expect, it, vi } from "vitest";
import { render, screen } from "@testing-library/react";
import { Glide } from "./Glide";

/** Where each row stands, by its words: jsdom has no layout. */
let tops: Record<string, number> = {};
const moved: { who: string; from: string }[] = [];
const animations: { onfinish?: () => void }[] = [];

function Page({ queue, list, on }: { queue: string[]; list: string[]; on?: string }) {
  const root = useRef<HTMLDivElement>(null);
  return (
    <div ref={root}>
      <div className="el-queue"><ul>{queue.map((id) => <li key={id} data-way-id={id}>queue {id}</li>)}</ul></div>
      <ul className="el-lib-list">{list.map((id) => <li key={id}><button data-row-id={id}>list {id}</button></li>)}</ul>
      <Glide root={root} on={on ?? queue.join(" ")} />
    </div>
  );
}
const reduce = (on: boolean) => vi.stubGlobal("matchMedia", () => ({ matches: on, addEventListener: () => undefined, removeEventListener: () => undefined }));

beforeEach(() => {
  moved.length = 0;
  animations.length = 0;
  reduce(false);
  vi.spyOn(Element.prototype, "getBoundingClientRect").mockImplementation(function (this: Element) {
    const top = tops[this.textContent ?? ""] ?? 0;
    return { top, bottom: top + 56, left: 0, right: 0, width: 0, height: 56, x: 0, y: top, toJSON: () => null } as DOMRect;
  });
  Element.prototype.animate = function (this: Element, frames: Keyframe[]) {
    moved.push({ who: this.textContent ?? "", from: String((frames[0].transform as string | undefined) ?? `opacity ${frames[0].opacity as number}`) });
    const animation = {} as Animation;
    animations.push(animation as unknown as { onfinish?: () => void });
    return animation;
  } as Element["animate"];
});
afterEach(() => {
  vi.restoreAllMocks();
  vi.unstubAllGlobals();
  delete (Element.prototype as Partial<Element>).animate;
});

describe("the movement from the queue to the list", () => {
  const before = { "queue a": 100, "queue b": 156, "list x": 250 };
  const after = { "queue b": 100, "list a": 200, "list x": 256 };

  it("the file goes from its row in the queue to its row in the list, over the others; each other row from where it was", () => {
    tops = before;
    const { rerender } = render(<Page queue={["a", "b"]} list={["x"]} />);
    tops = { ...before, ...after };
    // What stood there before is read before anything is drawn.
    vi.mocked(Element.prototype.getBoundingClientRect).mockImplementation(function (this: Element) {
      const places: Record<string, number> = screen.queryByText("list a") ? after : before;
      const top = places[this.textContent ?? ""] ?? 0;
      return { top, bottom: top + 56 } as unknown as DOMRect;
    });
    rerender(<Page queue={["b"]} list={["a", "x"]} />);
    expect(moved).toEqual([
      { who: "queue b", from: "translateY(56px)" },
      { who: "list a", from: "translateY(-100px)" },
      { who: "list x", from: "translateY(-6px)" },
    ]);
    const row = screen.getByText("list a").closest("li")!;
    expect(row).toHaveClass("el-way--over");
    animations[1].onfinish!();
    expect(row).not.toHaveClass("el-way--over");
  });

  it("a row that comes from nowhere only appears", () => {
    tops = { "list x": 100 };
    const { rerender } = render(<Page queue={[]} list={["x"]} />);
    rerender(<Page queue={["a"]} list={["x"]} />);
    expect(moved).toEqual([{ who: "queue a", from: "opacity 0" }]);
  });

  it("the same on a project's page: its search and its list go along", () => {
    const Project = ({ queue, list }: { queue: string[]; list: string[] }) => {
      const root = useRef<HTMLDivElement>(null);
      return (
        <div ref={root}>
          <ul>{queue.map((id) => <li key={id} data-way-id={id}>queue {id}</li>)}</ul>
          <div className="el-workspace-tools">search</div>
          <ul className="el-list">{list.map((id) => <li key={id}><button data-row-id={id}>list {id}</button></li>)}</ul>
          <Glide root={root} on={queue.join(" ")} />
        </div>
      );
    };
    tops = { "queue a": 100, search: 156, "list x": 220 };
    const { rerender } = render(<Project queue={["a"]} list={["x"]} />);
    vi.mocked(Element.prototype.getBoundingClientRect).mockImplementation(function (this: Element) {
      const places: Record<string, number> = screen.queryByText("list a") ? { search: 100, "list a": 164, "list x": 220 } : tops;
      const top = places[this.textContent ?? ""] ?? 0;
      return { top, bottom: top + 56 } as unknown as DOMRect;
    });
    rerender(<Project queue={[]} list={["a", "x"]} />);
    expect(moved).toEqual([{ who: "search", from: "translateY(56px)" }, { who: "list a", from: "translateY(-64px)" }]);
  });

  it("nothing moves while the files stay the same, whatever else is drawn", () => {
    tops = before;
    const { rerender } = render(<Page queue={["a"]} list={["x"]} />);
    tops = after;
    rerender(<Page queue={["a"]} list={["x", "y"]} />);
    expect(moved).toEqual([]);
  });

  it("nor with reduce motion: everything simply stands in its place", () => {
    reduce(true);
    tops = before;
    const { rerender } = render(<Page queue={["a", "b"]} list={["x"]} />);
    rerender(<Page queue={["b"]} list={["a", "x"]} />);
    expect(moved).toEqual([]);
  });
});
