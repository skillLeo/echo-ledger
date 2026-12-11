import { afterEach, describe, expect, it, vi } from "vitest";
import { render, waitFor } from "@testing-library/react";
import { materialShapes, usePillMaterial } from "./material";
import type { Material, MaterialShape } from "../../lib/ipc";

function boxed(el: HTMLElement, box: { x: number; y: number; width: number; height: number }, radius: string) {
  el.getBoundingClientRect = () => ({ ...box, left: box.x, top: box.y, right: box.x + box.width, bottom: box.y + box.height, toJSON: () => box }) as DOMRect;
  el.style.borderTopLeftRadius = radius;
}

function Page({ apply, menu = false }: { apply: (s: MaterialShape[], v: [number, number]) => Promise<Material>; menu?: boolean }) {
  usePillMaterial(apply);
  return (
    <div>
      <div data-material="" ref={(el) => { if (el) boxed(el, { x: 8, y: 8, width: 180, height: 32 }, "999px"); }} />
      {menu ? <div data-material="" ref={(el) => { if (el) boxed(el, { x: 8, y: 44, width: 200, height: 120 }, "8px"); }} /> : null}
    </div>
  );
}

afterEach(() => { delete document.documentElement.dataset.material; });

describe("the pill's material (PILL-07)", () => {
  it("names each marked shape with its radius, never more than half its height, and skips an empty one", () => {
    const host = document.createElement("div");
    const pill = document.createElement("div"); pill.dataset.material = ""; boxed(pill, { x: 8, y: 8, width: 180, height: 32 }, "999px");
    const empty = document.createElement("div"); empty.dataset.material = ""; boxed(empty, { x: 0, y: 0, width: 0, height: 0 }, "8px");
    const plain = document.createElement("div"); boxed(plain, { x: 0, y: 0, width: 50, height: 50 }, "8px");
    host.append(pill, empty, plain);
    expect(materialShapes(host)).toEqual([{ x: 8, y: 8, width: 180, height: 32, radius: 16 }]);
  });

  it("draws the veil only once the core says the HUD material is under the pill", async () => {
    let answer!: (m: Material) => void;
    const apply = vi.fn(() => new Promise<Material>((r) => { answer = r; }));
    render(<Page apply={apply} />);
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(1));
    expect(document.documentElement.dataset.material, "solid until the core answers").toBe("solid");
    expect(apply.mock.calls[0][0]).toEqual([{ x: 8, y: 8, width: 180, height: 32, radius: 16 }]);
    answer("hud");
    await waitFor(() => expect(document.documentElement.dataset.material).toBe("hud"));
  });

  it("stays solid when the core can't put the material in (Windows, Reduce transparency, or an error)", async () => {
    render(<Page apply={() => Promise.resolve("solid")} />);
    await waitFor(() => expect(document.documentElement.dataset.material).toBe("solid"));
    const failing = vi.fn(() => Promise.reject(new Error("no window")));
    render(<Page apply={failing} />);
    await waitFor(() => expect(failing).toHaveBeenCalled());
    expect(document.documentElement.dataset.material).toBe("solid");
  });

  it("sends the open menu as a second shape, and nothing again while the shapes stay the same", async () => {
    const apply = vi.fn(() => Promise.resolve<Material>("hud"));
    const { rerender } = render(<Page apply={apply} />);
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(1));
    rerender(<Page apply={apply} menu />);
    await waitFor(() => expect(apply).toHaveBeenCalledTimes(2));
    expect(apply.mock.calls[1][0]).toHaveLength(2);
    expect(apply.mock.calls[1][0][1]).toMatchObject({ y: 44, radius: 8 });
    window.dispatchEvent(new Event("resize"));
    await new Promise((r) => setTimeout(r, 50));
    expect(apply, "the same shapes are not sent twice").toHaveBeenCalledTimes(2);
  });
});
