// The shared text fields in one window, as the app draws them: SearchField empty (its placeholder) and with a query,
// TextField with a title being renamed, a small form (a name, a company still empty, a brief over three lines in a
// TextArea), and a menu's search field (the markup Menu draws for a list that can be searched). In Urdu (the default)
// the labels are the catalogue's (src/i18n/ur.json) through t(), and the values have Nastaliq's tallest and deepest
// strokes: words that start with ک or گ, a ے, a final م. "&lang=en" is the same window in English, and "&values=ur" puts
// the Urdu values in it (Urdu typed with the app in English). scripts/urduFields.mjs takes its pictures and measures each
// field's ink, not focused and focused. "&part=controls" is the page of the other controls instead: buttons, tabs, a menu's
// rows and the rest, each with the same seven words of the catalogue and then with seven in Latin letters and digits (a
// number, a time, a plan, a price), for the room over and under those words; and the places that say only one thing.
//   urduFields.html?platform=macos|windows&theme=light|dark&lang=ur|en&values=ur|en[&part=controls]
import React, { useState, type ReactNode } from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import "../../src/v2/styles/classicForms.css";
import { applyTitlebar, titlebarMode } from "../../src/lib/titlebar";
import { preloadArabicScriptFonts } from "../../src/lib/fonts";
import { fieldDir, setLanguage, t } from "../../src/i18n";
import { Badge, Button, Card, Chip, Icon, Icons, List, ListRow, Menu, SearchField, Segmented, Select, SplitButton, Tabs, TextArea, TextField } from "../../src/v2/components";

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

/** One control with several words: `box` is what the eye sees as the control, the words' room is measured inside it; `part`: only that part's words (a key, a count). */
function Line({ name, box, part, children }: { name: string; box: string; part?: string; children: ReactNode }) {
  return (
    <div data-control={name} data-box={box} data-part={part} style={{ display: "grid", gridTemplateColumns: "160px 1fr", alignItems: "center", gap: 16 }}>
      <span lang="en" dir="ltr" className="el-caption">{name}</span>
      <div style={{ display: "flex", alignItems: "center", gap: 24 }}>{children}</div>
    </div>
  );
}

/** What stands among Urdu words in the app: a number, a time, a plan, a price, keys, a language, a project. */
const LATIN = ["3", "1:35", "Pro", "US$12", "Ctrl+K", "English", "Acme"];
const none = () => undefined;

/** Every control with each of these words. */
function Shared({ words, kind = "" }: { words: string[]; kind?: string }) {
  const items = words.map((label, i) => ({ value: String(i), label }));
  return (
    <>
      <Line name={`main button${kind}`} box=".el-button">{words.map((w) => <Button key={w} variant="primary">{w}</Button>)}</Line>
      <Line name={`button${kind}`} box=".el-button">{words.map((w) => <Button key={w}>{w}</Button>)}</Line>
      <Line name={`quiet button${kind}`} box=".el-button">{words.map((w) => <Button key={w} variant="quiet">{w}</Button>)}</Line>
      <Line name={`small button${kind}`} box=".el-button">{words.map((w) => <Button key={w} size="sm">{w}</Button>)}</Line>
      <Line name={`split button${kind}`} box=".el-split__main">{words.map((w) => <SplitButton key={w} label={w} menuLabel={t("More")} items={[]} onClick={none} />)}</Line>
      <Line name={`select${kind}`} box=".el-select__control">{words.map((w) => <Select key={w} label={w} hideLabel value={w} options={[{ value: w, label: w }]} onChange={none} />)}</Line>
      <Line name={`chip${kind}`} box=".el-chip">{words.map((w, i) => <Chip key={w} label={w} selected={i === 1} onToggle={none} />)}</Line>
      <Line name={`badge${kind}`} box=".el-badge">{words.map((w, i) => <Badge key={w} tone={i % 2 ? "accent" : "neutral"}>{w}</Badge>)}</Line>
      <Line name={`tab${kind}`} box=".el-tab"><Tabs label={t("Details")} tabs={items} value="1" onChange={none} /></Line>
      <Line name={`choice${kind}`} box=".el-segmented__item"><Segmented label={t("Details")} options={items} value="1" onChange={none} /></Line>
      <Line name={`menu row${kind}`} box=".el-menu__option">
        <ul className="el-menu" role="menu" aria-label={t("More")} style={{ position: "static", minInlineSize: 240 }}>
          {words.map((w, i) => (
            <li key={w} role="none" className="el-menu__item">
              <div role="menuitem" className="el-menu__option" data-active={i === 1 || undefined}><span className="el-menu__label"><bdi>{w}</bdi></span></div>
            </li>
          ))}
        </ul>
      </Line>
      <Line name={`row${kind}`} box=".el-row"><List label={t("Library")}>{words.map((w, i) => <ListRow key={w} title={w} selected={i === 1} onClick={none} />)}</List></Line>
      <Line name={`row of two lines${kind}`} box=".el-row"><List label={t("Settings")}>{words.map((w) => <ListRow key={w} title={w} meta={w} onClick={none} />)}</List></Line>
    </>
  );
}

/** The other controls, in the app's shell (its rules set their heights). The words: tall strokes, none, a deep last letter. */
function Controls() {
  const words = [t("Save"), t("Cancel"), t("Share"), t("Unread"), t("Copy"), t("Details"), t("Help")];
  return (
    <div className="el-shell--nav" style={{ padding: 48, display: "grid", gridTemplateColumns: "1fr", gap: 32 }}>
      <Shared words={words} />
      <Shared words={LATIN} kind=", Latin" />
      {/* A key or a count beside an Urdu word, and the two buttons with the tallest words. */}
      <Line name="title row's keys" box=".el-titlerow__search" part=".el-titlerow__keys">
        {["Ctrl+K", "⌘K"].map((keys) => (
          <button key={keys} type="button" className="el-titlerow__search el-titlerow__search--button" style={{ inlineSize: 240 }}>
            <Icon icon={Icons.SearchIcon} /><span className="el-titlerow__placeholder">{t("Search")}</span><kbd className="el-titlerow__keys" dir="ltr" data-keys={keys} aria-hidden="true" />
          </button>
        ))}
      </Line>
      <Line name="menu row's key and count" box=".el-menu__option" part=".el-menu__shortcut">
        <ul className="el-menu" role="menu" aria-label={t("More")} style={{ position: "static", minInlineSize: 240 }}>
          <li role="none" className="el-menu__item"><div role="menuitem" className="el-menu__option"><span className="el-menu__label"><bdi>{t("Copy")}</bdi></span><kbd className="el-menu__shortcut el-caption" dir="ltr">Ctrl+K</kbd></div></li>
          <li role="none" className="el-menu__item"><div role="menuitem" className="el-menu__option"><span className="el-menu__label"><bdi>{t("Share")}</bdi></span><span className="el-menu__shortcut el-caption el-num">3</span></div></li>
        </ul>
      </Line>
      <Line name="tab's count" box=".el-tab" part=".el-tab__count"><Tabs label={t("Details")} tabs={words.map((label, i) => ({ value: String(i), label, count: i + 1 }))} value="1" onChange={none} /></Line>
      <Line name="Library tab's count" box=".el-lib-tabs__tab" part=".el-lib-tabs__count">
        <div className="el-lib-tabs">{words.map((w, i) => <button key={w} type="button" className="el-lib-tabs__tab">{w}<span className="el-lib-tabs__count el-num">{i + 1}</span></button>)}</div>
      </Line>
      <Line name="recording's Export" box=".el-button">
        <div className="el-recording__actions"><Menu label={t("Export")} items={[]} button={{ icon: Icons.DownloadIcon, iconEnd: Icons.ChevronDownIcon, text: t("Export") }} /></div>
      </Line>
      <Line name="payment window's button" box=".btn">
        {/* A classic window: it stands on the page itself, whose words are 14 px. */}
        <div data-design="v2"><div className="sheet-backdrop" style={{ position: "static", padding: 0, fontSize: 14 }}><div className="sheet"><div className="flow-go"><button type="button" className="btn primary">{t("Add payment receipt")}</button></div></div></div></div>
      </Line>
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
