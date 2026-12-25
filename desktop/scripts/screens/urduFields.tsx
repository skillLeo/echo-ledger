// The shared text fields in one window, as the app draws them: SearchField empty (its placeholder) and with a query,
// TextField with a title being renamed, a small form (a name, a company still empty, a brief over three lines in a
// TextArea), and a menu's search field (the markup Menu draws for a list that can be searched). In Urdu (the default)
// the labels are the catalogue's (src/i18n/ur.json) through t(), and the values have Nastaliq's tallest and deepest
// strokes: words that start with ک or گ, a ے, a final م. "&lang=en" is the same window in English, and "&values=ur" puts
// the Urdu values in it (Urdu typed with the app in English). scripts/urduFields.mjs takes its pictures and measures each
// field's ink, not focused and focused.
//   urduFields.html?platform=macos|windows&theme=light|dark&lang=ur|en&values=ur|en
import React, { useState } from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import { applyTitlebar, titlebarMode } from "../../src/lib/titlebar";
import { preloadArabicScriptFonts } from "../../src/lib/fonts";
import { fieldDir, setLanguage, t } from "../../src/i18n";
import { Card, SearchField, TextArea, TextField } from "../../src/v2/components";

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

void (urdu ? setLanguage("ur") : Promise.resolve()).then(async () => {
  await preloadArabicScriptFonts();
  ReactDOM.createRoot(document.getElementById("root")!).render(
    <React.StrictMode>
      <div className="el-root" data-ready="true"><Fields /></div>
    </React.StrictMode>,
  );
});
