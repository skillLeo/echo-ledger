import { afterEach, describe, expect, it, vi } from "vitest";
import { render, waitFor } from "@testing-library/react";
import { materialShapes, usePillMaterial } from "./material";
import type { Material, MaterialShape } from "../../lib/ipc";

function boxed(el: HTMLElement, box: { x: number; y: number; width: number; height: number }, radius: string) {
  el.getBoundingClientRect = () => ({ ...box, left: box.x, top: box.y, right: box.x + box.width, bottom: box.y + box.height, toJSON: () => box }) as DOMRect;
  el.style.borderTopLeftRadius = radius;
}

type Listen = (cb: () => void) => Promise<() => void>;

function Page({ apply, menu = false, pill = true, onChanged }: { apply: (s: MaterialShape[], v: [number, number]) => Promise<Material>; menu?: boolean; pill?: boolean; onChanged?: Listen }) {
  usePillMaterial(apply, onChanged);
  return (
    <div>
      {pill ? <div data-material="" data-testid="pill" ref={(el) => { if (el) boxed(el, { x: 8, y: 8, width: 180, height: 32 }, "999px"); }} /> : null}
      {menu ? <div data-material="" data-testid="menu" ref={(el) => { if (el) boxed(el, { x: 8, y: 44, width: 200, height: 120 }, "8px"); }} /> : null}
    </div>
  );
}

const on = (id: string) => document.querySelector(`[data-testid="${id}"]`)?.hasAttribute("data-material-on");
const sized = (height: number) => Object.defineProperty(window, "innerHeight", { configurable: true, value: height });
const tall = window.innerHeight;

afterEach(() => { delete document.documentElement.dataset.material; sized(tall); });

describe("the pill's material (PILL-07)", () => {
  it("names each marked shape with its radius, never more than half its height, and skips an empty one", () => {
    const host = document.createElement("div");
    const pill = document.createElement("div"); pill.dataset.material = ""; boxed(pill, { x: 8, y: 8, width: 180, height: 32 }, "999px");
    const empty = document.createElement("div"); empty.dataset.material = ""; boxed(empty, { x: 0, y: 0, width: 0, height: 0 }, "8px");
    const plain = document.createElement("div"); boxed(plain, { x: 0, y: 0, width: 50, height: 50 }, "8px");
    host.append(pill, empty, plain);
    expect(materialShapes(host)).toEqual([{ x: 8, y: 8, width: 180, height: 32, radius: 16 }]);
  });

  it("sends where a shape ends up, not where its opening scale draws it now", () => {
    const host = document.createElement("div");
    const menu = document.createElement("div"); menu.dataset.material = "";
    // 200 × 120 at (8, 44), drawn at 96 % from its middle and 4 px higher (the first frame of its opening).
    boxed(menu, { x: 12, y: 42.4, width: 192, height: 115.2 }, "8px");
    menu.style.transform = "matrix(0.96, 0, 0, 0.96, 0, -4)";
    menu.style.transformOrigin = "100px 60px";
    host.append(menu);
    const [shape] = materialShapes(host);
    expect(shape.x).toBeCloseTo(8);
    expect(shape.y).toBeCloseTo(44);
    expect(shape.width).toBeCloseTo(200);
    expect(shape.height).toBeCloseTo(120);
  });

  it("draws the veil on a shape only once the core says the HUD material is under it", async () => {
    let answer!: (m: Material) => void;
    const apply = vi.fn(() => new Promise<Material>((r) => { answer = r; }));
    render(<Page apply={apply} />);
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(1));
    expect(document.documentElement.dataset.material, "solid until the core answers").toBe("solid");
    expect(on("pill")).toBe(false);
    expect(apply.mock.calls[0][0]).toEqual([{ x: 8, y: 8, width: 180, height: 32, radius: 16 }]);
    answer("hud");
    await waitFor(() => expect(document.documentElement.dataset.material).toBe("hud"));
    expect(on("pill")).toBe(true);
  });

  it("keeps a new shape solid until the core has put the material under it too", async () => {
    const answers: ((m: Material) => void)[] = [];
    const apply = vi.fn(() => new Promise<Material>((r) => { answers.push(r); }));
    const { rerender } = render(<Page apply={apply} />);
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(1));
    answers[0]("hud");
    await waitFor(() => expect(on("pill")).toBe(true));
    rerender(<Page apply={apply} menu />);
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(2));
    expect(on("menu"), "the menu: solid while the core works").toBe(false);
    expect(on("pill"), "the pill did not move: its material stays").toBe(true);
    answers[1]("hud");
    await waitFor(() => expect(on("menu")).toBe(true));
  });

  it("stays solid when the core can't put the material in (Windows, Reduce transparency, or an error)", async () => {
    render(<Page apply={() => Promise.resolve("solid")} />);
    await waitFor(() => expect(document.documentElement.dataset.material).toBe("solid"));
    expect(on("pill")).toBe(false);
    const failing = vi.fn(() => Promise.reject(new Error("no window")));
    render(<Page apply={failing} />);
    await waitFor(() => expect(failing).toHaveBeenCalled());
    expect(document.documentElement.dataset.material).toBe("solid");
  });

  it("sends the open menu as a second shape, and nothing again while the shapes and the window stay the same", async () => {
    const apply = vi.fn(() => Promise.resolve<Material>("hud"));
    const { rerender } = render(<Page apply={apply} />);
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(1));
    rerender(<Page apply={apply} menu />);
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(2));
    expect(apply.mock.calls[1][0]).toHaveLength(2);
    expect(apply.mock.calls[1][0][1]).toMatchObject({ y: 44, radius: 8 });
    window.dispatchEvent(new Event("resize"));
    await new Promise((r) => setTimeout(r, 50));
    expect(apply, "the same shapes in the same window are not sent twice").toHaveBeenCalledTimes(2);
  });

  it("sends again when the window changes size, even with the same shapes", async () => {
    const apply = vi.fn(() => Promise.resolve<Material>("hud"));
    render(<Page apply={apply} />);
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(1));
    sized(300);
    window.dispatchEvent(new Event("resize"));
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(2));
    expect(apply.mock.calls[1][1][1]).toBe(300);
    expect(apply.mock.calls[1][0], "the same shapes").toEqual(apply.mock.calls[0][0]);
  });

  it("asks one call at a time, and sends what changed meanwhile once the core answers", async () => {
    const answers: ((m: Material) => void)[] = [];
    const apply = vi.fn(() => new Promise<Material>((r) => { answers.push(r); }));
    render(<Page apply={apply} />);
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(1));
    sized(300);
    window.dispatchEvent(new Event("resize"));
    await new Promise((r) => setTimeout(r, 50));
    expect(apply, "not while the core is still working").toHaveBeenCalledTimes(1);
    answers[0]("hud");
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(2));
    expect(apply.mock.calls[1][1][1]).toBe(300);
  });

  it("puts the veil back on a shape that left and came back to where the material still is", async () => {
    const apply = vi.fn(() => Promise.resolve<Material>("hud"));
    render(<Page apply={apply} />);
    await waitFor(() => expect(on("pill")).toBe(true));
    const pill = document.querySelector<HTMLElement>('[data-testid="pill"]')!;
    pill.removeAttribute("data-material-on"); // as when it moved away for a moment
    window.dispatchEvent(new Event("resize"));
    await waitFor(() => expect(on("pill")).toBe(true));
    expect(apply, "nothing new to send").toHaveBeenCalledTimes(1);
  });

  it("treats an answer asked for before Reduce transparency changed as solid, and asks again", async () => {
    let changed: () => void = () => undefined;
    const onChanged = vi.fn<Listen>((cb) => { changed = cb; return Promise.resolve(() => undefined); });
    const answers: ((m: Material) => void)[] = [];
    const apply = vi.fn(() => new Promise<Material>((r) => { answers.push(r); }));
    render(<Page apply={apply} onChanged={onChanged} />);
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(1));
    changed();
    answers[0]("hud");
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(2));
    expect(on("pill"), "the older answer is not trusted").toBe(false);
    expect(document.documentElement.dataset.material).toBe("solid");
    answers[1]("hud");
    await waitFor(() => expect(on("pill")).toBe(true));
  });

  it("sends again when the core says Reduce transparency changed", async () => {
    let changed: () => void = () => undefined;
    const onChanged = vi.fn<Listen>((cb) => { changed = cb; return Promise.resolve(() => undefined); });
    const answers: Material[] = ["hud", "solid"];
    const apply = vi.fn(() => Promise.resolve<Material>(answers.shift() ?? "solid"));
    render(<Page apply={apply} onChanged={onChanged} />);
    await waitFor(() => expect(on("pill")).toBe(true));
    changed();
    expect(on("pill"), "solid at once, before the core answers").toBe(false);
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(2));
    await waitFor(() => expect(document.documentElement.dataset.material).toBe("solid"));
    expect(on("pill"), "Reduce transparency on: solid again").toBe(false);
  });

  it("never names the page's root, whose data-material only says which surface to draw (D-300)", async () => {
    // In the pill's window the root's box is the whole window: named, it put the material over all of it, and kept it
    // there after the pill was gone.
    const root = document.documentElement;
    boxed(root, { x: 0, y: 0, width: 352, height: 84 }, "0px");
    try {
      root.dataset.material = "hud";
      expect(materialShapes(), "a page with no pill names nothing").toEqual([]);
      const apply = vi.fn(() => Promise.resolve<Material>("hud"));
      const { rerender } = render(<Page apply={apply} />);
      await waitFor(() => expect(apply).toHaveBeenCalledTimes(1));
      expect(apply.mock.calls[0][0], "the pill only").toEqual([{ x: 8, y: 8, width: 180, height: 32, radius: 16 }]);
      // The pill hides (its page draws nothing, the window stays up see-through): no shape at all, nothing left on screen.
      rerender(<Page apply={apply} pill={false} />);
      await waitFor(() => expect(apply).toHaveBeenCalledTimes(2));
      expect(apply.mock.calls[1][0], "no material once the pill is gone").toEqual([]);
    } finally {
      delete (root as { getBoundingClientRect?: unknown }).getBoundingClientRect;
      root.style.borderTopLeftRadius = "";
    }
  });
});
