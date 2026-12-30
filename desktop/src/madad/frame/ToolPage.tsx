// What opens over a button of the bottom bar: a title, and the way to close it where it covers the page.
import type { ReactNode } from "react";
import { word, type WindowLang } from "../words";
import { IconButton } from "./BarButton";
import { menuProps } from "./menuText";

export function ToolPage({ lang, heading, isSaid = false, onClose, children }: { lang: WindowLang; heading: string; /** The row under it says the same: with nothing to press beside it, the heading is only heard. */ isSaid?: boolean; onClose: (() => void) | null; children: ReactNode }) {
  return (
    <div className="mdt" {...menuProps(lang)}>
      <div className="mda-head" data-heard={(isSaid && !onClose) || undefined}><h2 className="mda-title">{heading}</h2>{onClose && <IconButton icon="close" label={word("agreed.close", lang)} onPress={onClose} />}</div>
      {children}
    </div>
  );
}
