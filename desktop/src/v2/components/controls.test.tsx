import { describe, expect, it, vi } from "vitest";
import { fireEvent, render, screen } from "@testing-library/react";
import { useState } from "react";
import { Button } from "./Button";
import { SearchField, TextField } from "./fields";
import { Select } from "./Select";
import { Dialog } from "./Dialog";
import { Checkbox, RadioGroup, Toggle } from "./choices";
import { Badge, Status } from "./Badge";
import { EmptyState } from "./EmptyState";
import { Loading, Progress, Skeleton, SkeletonRow } from "./Skeleton";
import { SearchIcon, TrashIcon } from "./icons";

describe("Button", () => {
  it.each(["primary", "secondary", "quiet", "danger"] as const)("draws the %s variant as a real button", (variant) => {
    render(<Button variant={variant}>Share</Button>);
    const button = screen.getByRole("button", { name: "Share" });
    expect(button).toHaveClass("el-button", `el-button--${variant}`);
    expect(button).toHaveAttribute("type", "button");
  });

  it("takes the sizes and names an icon-only button by its aria-label", () => {
    render(<><Button size="sm">Small</Button><Button size="lg">Large</Button><Button icon={TrashIcon} aria-label="Delete recording" /></>);
    expect(screen.getByRole("button", { name: "Small" })).toHaveClass("el-button--sm");
    expect(screen.getByRole("button", { name: "Large" })).toHaveClass("el-button--lg");
    const icon = screen.getByRole("button", { name: "Delete recording" });
    expect(icon).toHaveClass("el-button--icon");
    expect(icon.querySelector("svg")).toHaveAttribute("aria-hidden", "true");
  });

  it("while loading stays focusable, says it is busy and ignores presses", () => {
    const onClick = vi.fn();
    render(<Button loading loadingLabel="Saving…" onClick={onClick}>Save</Button>);
    const button = screen.getByRole("button", { name: "Saving…" });
    expect(button).toHaveAttribute("aria-busy", "true");
    expect(button).not.toBeDisabled();
    button.focus();
    expect(button).toHaveFocus();
    fireEvent.click(button);
    expect(onClick).not.toHaveBeenCalled();
  });
});

describe("TextField and SearchField", () => {
  it("labels the input and reads the error and hint with it", () => {
    render(<TextField label="Workspace name" hint="Shown to everyone in it" error="A workspace needs a name" />);
    const input = screen.getByRole("textbox", { name: "Workspace name" });
    expect(input).toHaveAttribute("aria-invalid", "true");
    expect(input).toHaveAccessibleDescription("A workspace needs a name Shown to everyone in it");
  });

  it("search: named, clears with its button and with Esc", () => {
    function Search() {
      const [q, setQ] = useState("Qureshi");
      return <SearchField label="Search recordings" value={q} onChange={setQ} />;
    }
    render(<Search />);
    const box = screen.getByRole("searchbox", { name: "Search recordings" });
    expect(box).toHaveValue("Qureshi");
    fireEvent.click(screen.getByRole("button", { name: "Clear search" }));
    expect(box).toHaveValue("");
    expect(box).toHaveFocus();
    fireEvent.change(box, { target: { value: "Kestrel" } });
    fireEvent.keyDown(box, { key: "Escape" });
    expect(box).toHaveValue("");
    expect(screen.queryByRole("button", { name: "Clear search" })).toBeNull();
  });
});

describe("Select", () => {
  const OPTIONS = [
    { value: "ur", label: "Urdu" },
    { value: "en", label: "English" },
    { value: "ur-en", label: "Urdu and English" },
  ];
  function Language({ onChange = () => undefined }: { onChange?: (v: string) => void }) {
    const [v, setV] = useState("ur");
    return <Select label="Transcript language" options={OPTIONS} value={v} onChange={(x) => { setV(x); onChange(x); }} />;
  }

  it("opens on a press anywhere on the control, the value text included, not only the arrow", () => {
    render(<Language />);
    const control = screen.getByRole("combobox", { name: /Transcript language/ });
    expect(control).toHaveAttribute("aria-expanded", "false");
    fireEvent.click(screen.getByText("Urdu"));
    expect(control).toHaveAttribute("aria-expanded", "true");
    expect(screen.getByRole("listbox", { name: "Transcript language" })).toBeInTheDocument();
    expect(screen.getByRole("option", { name: "Urdu" })).toHaveAttribute("aria-selected", "true");
  });

  it("a press on the visible label focuses the control and opens it", () => {
    render(<Language />);
    const control = screen.getByRole("combobox");
    fireEvent.click(screen.getByText("Transcript language"));
    expect(control).toHaveFocus();
    expect(control).toHaveAttribute("aria-expanded", "true");
    fireEvent.click(screen.getByText("Transcript language"));
    expect(control).toHaveAttribute("aria-expanded", "true");
  });

  it("picks with the mouse and returns focus to the control", () => {
    const onChange = vi.fn();
    render(<Language onChange={onChange} />);
    const control = screen.getByRole("combobox");
    fireEvent.click(control);
    fireEvent.click(screen.getByRole("option", { name: "English" }));
    expect(onChange).toHaveBeenCalledWith("en");
    expect(screen.queryByRole("listbox")).toBeNull();
    expect(control).toHaveFocus();
    expect(control).toHaveAccessibleName("Transcript language English");
  });

  it("works from the keyboard: arrows move, Enter picks, Esc closes without a change", () => {
    const onChange = vi.fn();
    render(<Language onChange={onChange} />);
    const control = screen.getByRole("combobox");
    fireEvent.keyDown(control, { key: "ArrowDown" });
    expect(control).toHaveAttribute("aria-expanded", "true");
    fireEvent.keyDown(control, { key: "ArrowDown" });
    expect(control.getAttribute("aria-activedescendant")).toBe(screen.getByRole("option", { name: "English" }).id);
    fireEvent.keyDown(control, { key: "Escape" });
    expect(control).toHaveAttribute("aria-expanded", "false");
    expect(onChange).not.toHaveBeenCalled();
    fireEvent.keyDown(control, { key: "Enter" });
    fireEvent.keyDown(control, { key: "End" });
    fireEvent.keyDown(control, { key: "Enter" });
    expect(onChange).toHaveBeenCalledWith("ur-en");
  });

  it("a press gives it the focus (a Mac gives a button none), so Esc and the arrows reach the open list", () => {
    render(<Language />);
    const control = screen.getByRole("combobox");
    expect(control).not.toHaveFocus();
    fireEvent.click(control);
    expect(control).toHaveFocus();
  });

  it("a letter typed on it is its own, open or closed, and never reaches the window's shortcuts; it jumps to the match and opens there", () => {
    const heard = vi.fn();
    window.addEventListener("keydown", heard);
    try {
      render(<Language />);
      const control = screen.getByRole("combobox");
      fireEvent.click(control);
      fireEvent.keyDown(control, { key: "e" });
      expect(control.getAttribute("aria-activedescendant")).toBe(screen.getByRole("option", { name: "English" }).id);
      fireEvent.keyDown(control, { key: "n" });
      fireEvent.keyDown(control, { key: "Escape" });
      expect(control).toHaveAttribute("aria-expanded", "false");
      fireEvent.keyDown(control, { key: "n" });
      expect(control, "no choice begins with it: nothing opens").toHaveAttribute("aria-expanded", "false");
      fireEvent.keyDown(control, { key: "E" });
      expect(control.getAttribute("aria-activedescendant")).toBe(screen.getByRole("option", { name: "English" }).id);
      expect(heard).not.toHaveBeenCalled();
      // With ⌘ or Ctrl it is the window's (⌘K, ⌘F).
      fireEvent.keyDown(control, { key: "k", metaKey: true });
      expect(heard).toHaveBeenCalledTimes(1);
    } finally {
      window.removeEventListener("keydown", heard);
    }
  });

  it("closes on a press outside", () => {
    render(<><Language /><p>Outside</p></>);
    fireEvent.click(screen.getByRole("combobox"));
    fireEvent.pointerDown(screen.getByText("Outside"));
    expect(screen.queryByRole("listbox")).toBeNull();
  });

  it("a list opened with the mouse has the keyboard on a Mac too: arrows move, and one Esc closes the list, not the window around it", () => {
    // WebKit gives a button pressed with the mouse no focus (nor does fireEvent.click): it stays on the window's own box.
    const onClose = vi.fn();
    render(<div className="el-root"><Dialog open title="Move" onClose={onClose}><Language /></Dialog></div>);
    const control = screen.getByRole("combobox");
    screen.getByRole("dialog").focus();
    fireEvent.click(control);
    expect(control).toHaveFocus();
    fireEvent.keyDown(document.activeElement!, { key: "ArrowDown" });
    expect(control.getAttribute("aria-activedescendant")).toBe(screen.getByRole("option", { name: "English" }).id);
    fireEvent.keyDown(document.activeElement!, { key: "Escape" });
    expect(screen.queryByRole("listbox")).toBeNull();
    expect(onClose).not.toHaveBeenCalled();
    fireEvent.keyDown(document.activeElement!, { key: "Escape" });
    expect(onClose).toHaveBeenCalledTimes(1);
  });

  it("D-235: inside a dialog the list floats in its own layer over the dialog, never inside its body that clips it", () => {
    const onChange = vi.fn();
    const onClose = vi.fn();
    render(
      <Dialog open title="Move to project" onClose={onClose}>
        <Language onChange={onChange} />
      </Dialog>,
    );
    const control = screen.getByRole("combobox");
    fireEvent.click(control);
    const list = screen.getByRole("listbox", { name: "Transcript language" });
    // Not in the dialog's body (overflow: auto) nor the dialog (overflow: hidden), but the page's layer above them.
    expect(list.closest(".el-dialog__body")).toBeNull();
    expect(list.closest(".el-dialog")).toBeNull();
    expect(list.closest(".el-layer")).not.toBeNull();
    expect(list).toHaveClass("el-menu--floating");
    // Placed from the control (fixed, in the window), at least as wide as it.
    expect(list.style.left).toMatch(/px$/);
    expect(list.style.top).toMatch(/px$/);
    expect(list.style.visibility).not.toBe("hidden");
    // A press on an option is not "away": it picks, and neither the list nor the dialog closes first.
    fireEvent.pointerDown(screen.getByRole("option", { name: "English" }));
    expect(screen.getByRole("listbox")).toBeInTheDocument();
    fireEvent.mouseDown(screen.getByRole("option", { name: "English" }));
    fireEvent.click(screen.getByRole("option", { name: "English" }));
    expect(onChange).toHaveBeenCalledWith("en");
    expect(onClose).not.toHaveBeenCalled();
    expect(control).toHaveFocus();
    // The keyboard as anywhere else, Esc closing the list and not the dialog.
    fireEvent.keyDown(control, { key: "ArrowDown" });
    expect(control).toHaveAttribute("aria-expanded", "true");
    fireEvent.keyDown(control, { key: "Escape" });
    expect(control).toHaveAttribute("aria-expanded", "false");
    expect(onClose).not.toHaveBeenCalled();
  });

  it("D-235: the list's own CSS: fixed and as wide as its words, never the window's width", async () => {
    const { readFileSync } = await import("node:fs");
    const { join } = await import("node:path");
    const css = readFileSync(join(__dirname, "../styles/v2.css"), "utf8");
    expect(css).toContain(".el-menu--floating, .el-menu--floating[data-up] { position: fixed; inset: auto; }");
    expect(css).toContain(".el-select__list.el-menu--floating { min-inline-size: 0; }");
  });
});

describe("Toggle, Checkbox, Radio", () => {
  it("toggle is a named switch that flips", () => {
    function T() {
      const [on, setOn] = useState(false);
      return <Toggle label="Auto-transcribe after calls" checked={on} onChange={setOn} />;
    }
    render(<T />);
    const sw = screen.getByRole("switch", { name: "Auto-transcribe after calls" });
    expect(sw).toHaveAttribute("aria-checked", "false");
    fireEvent.click(sw);
    expect(sw).toHaveAttribute("aria-checked", "true");
  });

  it("a hidden-label toggle keeps its name", () => {
    render(<Toggle label="Live captions" hideLabel checked onChange={() => undefined} />);
    expect(screen.getByRole("switch", { name: "Live captions" })).toHaveAttribute("aria-checked", "true");
  });

  it("checkbox is labelled and checks from its label", () => {
    render(<Checkbox label="Also delete the transcript" />);
    const box = screen.getByRole("checkbox", { name: "Also delete the transcript" });
    fireEvent.click(screen.getByText("Also delete the transcript"));
    expect(box).toBeChecked();
  });

  it("radio group has a legend and one choice", () => {
    function G() {
      const [v, setV] = useState<"system" | "light" | "dark">("system");
      return <RadioGroup legend="Theme" name="theme" value={v} onChange={setV}
        options={[{ value: "system", label: "System" }, { value: "light", label: "Light" }, { value: "dark", label: "Dark" }]} />;
    }
    render(<G />);
    expect(screen.getByRole("group", { name: "Theme" })).toBeInTheDocument();
    fireEvent.click(screen.getByRole("radio", { name: "Dark" }));
    expect(screen.getByRole("radio", { name: "Dark" })).toBeChecked();
    expect(screen.getByRole("radio", { name: "System" })).not.toBeChecked();
  });
});

describe("Badge, Status, EmptyState", () => {
  it("badge and status carry words, not only colour", () => {
    render(<><Badge tone="warning">Untranscribed</Badge><Status kind="recording" live>Recording 02:14</Status></>);
    expect(screen.getByText("Untranscribed")).toHaveClass("el-badge--warning");
    expect(screen.getByRole("status")).toHaveTextContent("Recording 02:14");
  });

  it("empty state has a heading, a sentence and one action", () => {
    render(<EmptyState icon={SearchIcon} title="No recordings match" body="Try another word." action={<Button>Clear filters</Button>} />);
    expect(screen.getByRole("heading", { name: "No recordings match" })).toBeInTheDocument();
    expect(screen.getByRole("region", { name: "No recordings match" })).toContainElement(screen.getByRole("button", { name: "Clear filters" }));
  });
});

describe("Skeleton, Loading, Progress", () => {
  it("loading is one busy status named in words; its shapes are hidden and still", () => {
    const { container } = render(<Loading label="Loading recordings"><SkeletonRow /><Skeleton shape="title" width="short" /></Loading>);
    expect(screen.getByRole("status", { busy: true })).toHaveTextContent("Loading recordings");
    const shapes = container.querySelectorAll(".el-skeleton");
    expect(shapes.length).toBe(6);
    for (const s of shapes) expect(s.closest("[aria-hidden=true]")).not.toBeNull();
    expect(container.querySelector("[class*=shimmer], [class*=spin]")).toBeNull();
  });

  it("progress is a determinate bar with its value in words", () => {
    render(<Progress label="Transcribing" value={3} max={8} valueText="3 of 8 parts" />);
    const bar = screen.getByRole("progressbar", { name: "Transcribing" });
    expect(bar).toHaveAttribute("aria-valuenow", "3");
    expect(bar).toHaveAttribute("aria-valuetext", "3 of 8 parts");
    expect(bar.firstElementChild).toHaveStyle({ inlineSize: "37.5%" });
  });

  it("an error empty state is announced", () => {
    render(<EmptyState tone="error" title="The library didn't load" action={<Button>Try again</Button>} />);
    expect(screen.getByRole("alert")).toHaveTextContent("The library didn't load");
  });
});
