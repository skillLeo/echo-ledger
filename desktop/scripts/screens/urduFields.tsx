// The shared text fields in one window, as the app draws them: SearchField empty (its placeholder) and with a query,
// TextField with a title being renamed, a small form (a name, a company still empty, a brief over three lines in a
// TextArea), and a menu's search field (the markup Menu draws for a list that can be searched). In Urdu (the default)
// the labels are the catalogue's (src/i18n/ur.json) through t(), and the values have Nastaliq's tallest and deepest
// strokes: words that start with ک or گ, a ے, a final م. "&lang=en" is the same window in English, and "&values=ur" puts
// the Urdu values in it (Urdu typed with the app in English). scripts/urduFields.mjs takes its pictures and measures each
// field's ink, not focused and focused. "&part=controls" is the page of the other controls instead: buttons, tabs, a menu's
// rows and the rest, each with the same seven words of the catalogue, for the room over and under those words.
//   urduFields.html?platform=macos|windows&theme=light|dark&lang=ur|en&values=ur|en[&part=controls]
import React, { useState, type ReactNode } from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import { applyTitlebar, titlebarMode } from "../../src/lib/titlebar";
import { preloadArabicScriptFonts } from "../../src/lib/fonts";
import { fieldDir, setLanguage, t } from "../../src/i18n";
import { Badge, Button, Card, Chip, List, ListRow, SearchField, Segmented, Select, SplitButton, Tabs, TextArea, TextField } from "../../src/v2/components";

const params = new URLSearchParams(location.search);
const platform = params.get("platform") === "windows" ? "windows" : "macos";
const theme = params.get("theme") === "dark" ? "dark" : "light";
const urdu = params.get("lang") !== "en";
const urduValues = (params.get("values") ?? (urdu ? "ur" : "en")) === "ur";
document.documentElement.dataset.theme = theme;
document.documentElement.style.colorScheme = theme;
document.documentElement.dataset.platform = platform;
applyTitlebar(titlebarMode(platform, false));

const VALUES = urduValues
  ? { query: "جمعے کی میٹنگ", title: "گفتگو: سپلائر کے ساتھ ہفتے کی میٹنگ", name: "عائشہ خان", label: "گھر",
    brief: "کیجیے: قیمت اور ادائیگی کی شرائط پر بات۔\nمارچ کی رسید کا جواب بھی چاہیے۔\nکمپنی کے ساتھ اگلی میٹنگ کا وقت طے کریں۔" }
  : { query: "Friday meeting", title: "Talk: weekly meeting with the supplier", name: "Ayesha Khan", label: "Home",
    brief: "Please: the price and the payment terms.\nThe March invoice needs an answer too.\nAgree a time for the next meeting with the company." };
/** A placeholder is in the window's language, whatever is typed. */
const COMPANY = urdu ? "کیسٹرل فوڈز" : "Kestrel Foods";

function Fields() {
  const [empty, setEmpty] = useState("");
  const [query, setQuery] = useState(VALUES.query);
  const [title, setTitle] = useState(VALUES.title);
  const [name, setName] = useState(VALUES.name);
  const [company, setCompany] = useState("");
  const [brief, setBrief] = useState(VALUES.brief);
  const [label, setLabel] = useState(VALUES.label);
  return (
    <div className="el-page el-page--wide" style={{ paddingBlockStart: 56, display: "grid", gap: 16, maxInlineSize: 720 }}>
      <Card label={t("Search")}>
        <div style={{ display: "grid", gap: 12, padding: 16 }}>
          <SearchField label={t("Search settings")} value={empty} onChange={setEmpty} data-probe="search-empty" />
          <SearchField label={t("Search recordings")} value={query} onChange={setQuery} data-probe="search-query" />
        </div>
      </Card>
      <Card label={t("Rename")}>
        <div style={{ display: "grid", gap: 12, padding: 16 }}>
          <TextField label={t("Title")} value={title} onChange={(e) => setTitle(e.target.value)} data-probe="rename" />
        </div>
      </Card>
      <Card label={t("Brief")}>
        <div style={{ display: "grid", gap: 16, padding: 16 }}>
          <TextField label={t("Your name")} value={name} onChange={(e) => setName(e.target.value)} data-probe="form-name" />
          <TextField label={t("Company")} value={company} placeholder={COMPANY} onChange={(e) => setCompany(e.target.value)} data-probe="form-company" />
          <TextArea label={t("Brief")} value={brief} rows={3} onChange={(e) => setBrief(e.target.value)} data-probe="form-brief" />
        </div>
      </Card>
      <div style={{ position: "relative" }}>
        <ul className="el-menu" role="menu" aria-label={t("Labels")} style={{ position: "static", maxInlineSize: 320 }}>
          <li role="none" className="el-menu__search">
            <input type="text" className="el-menu__search-field" aria-label={t("Search labels")} placeholder={t("Search labels")} value={label}
              dir={fieldDir(label, t("Search labels"))} onChange={(e) => setLabel(e.target.value)} data-probe="menu-search" />
          </li>
        </ul>
      </div>
    </div>
  );
}

/** One control with several words: `box` is what the eye sees as the control, the words' room is measured inside it. */
function Line({ name, box, children }: { name: string; box: string; children: ReactNode }) {
  return (
    <div data-control={name} data-box={box} style={{ display: "grid", gridTemplateColumns: "160px 1fr", alignItems: "center", gap: 16 }}>
      <span lang="en" dir="ltr" className="el-caption">{name}</span>
      <div style={{ display: "flex", alignItems: "center", gap: 24 }}>{children}</div>
    </div>
  );
}

/** The other controls, in the app's shell (its rules set their heights). The words: tall strokes, none, a deep last letter. */
function Controls() {
  const words = [t("Save"), t("Cancel"), t("Share"), t("Unread"), t("Copy"), t("Details"), t("Help")];
  const none = () => undefined;
  const items = words.map((label, i) => ({ value: String(i), label }));
  return (
    <div className="el-shell--nav" style={{ padding: 48, display: "grid", gridTemplateColumns: "1fr", gap: 32 }}>
      <Line name="main button" box=".el-button">{words.map((w) => <Button key={w} variant="primary">{w}</Button>)}</Line>
      <Line name="button" box=".el-button">{words.map((w) => <Button key={w}>{w}</Button>)}</Line>
      <Line name="quiet button" box=".el-button">{words.map((w) => <Button key={w} variant="quiet">{w}</Button>)}</Line>
      <Line name="small button" box=".el-button">{words.map((w) => <Button key={w} size="sm">{w}</Button>)}</Line>
      <Line name="split button" box=".el-split__main">{words.map((w) => <SplitButton key={w} label={w} menuLabel={t("More")} items={[]} onClick={none} />)}</Line>
      <Line name="select" box=".el-select__control">{words.map((w) => <Select key={w} label={w} hideLabel value={w} options={[{ value: w, label: w }]} onChange={none} />)}</Line>
      <Line name="chip" box=".el-chip">{words.map((w, i) => <Chip key={w} label={w} selected={i === 1} onToggle={none} />)}</Line>
      <Line name="badge" box=".el-badge">{words.map((w, i) => <Badge key={w} tone={i % 2 ? "accent" : "neutral"}>{w}</Badge>)}</Line>
      <Line name="tab" box=".el-tab"><Tabs label={t("Details")} tabs={items} value="1" onChange={none} /></Line>
      <Line name="choice" box=".el-segmented__item"><Segmented label={t("Details")} options={items} value="1" onChange={none} /></Line>
      <Line name="menu row" box=".el-menu__option">
        <ul className="el-menu" role="menu" aria-label={t("More")} style={{ position: "static", minInlineSize: 240 }}>
          {words.map((w, i) => (
            <li key={w} role="none" className="el-menu__item">
              <div role="menuitem" className="el-menu__option" data-active={i === 1 || undefined}><span className="el-menu__label"><bdi>{w}</bdi></span></div>
            </li>
          ))}
        </ul>
      </Line>
      <Line name="row" box=".el-row"><List label={t("Library")}>{words.map((w, i) => <ListRow key={w} title={w} selected={i === 1} onClick={none} />)}</List></Line>
      <Line name="row of two lines" box=".el-row"><List label={t("Settings")}>{words.map((w) => <ListRow key={w} title={w} meta={w} onClick={none} />)}</List></Line>
    </div>
  );
}

void (urdu ? setLanguage("ur") : Promise.resolve()).then(async () => {
  await preloadArabicScriptFonts();
  ReactDOM.createRoot(document.getElementById("root")!).render(
    <React.StrictMode>
      <div className="el-root" data-ready="true">{params.get("part") === "controls" ? <Controls /> : <Fields />}</div>
    </React.StrictMode>,
  );
});
