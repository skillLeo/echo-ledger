// People & projects (flag md_people) on the design's invented people, for the pictures of MC-10 and for trying it by hand.
//   madadPeople.html?page=list|person|teach|first&tab=facts|calls|documents|rules&lang=en|ar|ur&theme=dark|light
//     &platform=macos|windows&state=loading|failed|offline
//     &only=calls (there are calls, and nobody yet) &only=server (what the server cannot do yet is missing, as in the app)
// The side bar is only the app's place around the page: nothing in it does anything here.
import React from "react";
import ReactDOM from "react-dom/client";
import "../../src/styles.css";
import conf from "../../src-tauri/tauri.conf.json";
import { applyTitlebar, titlebarMode } from "../../src/lib/titlebar";
import { setLanguage } from "../../src/i18n";
import { Icons, NavItem, Sidebar } from "../../src/v2/components";
import { People, type PeopleView } from "../../src/v2/people/People";
import type { PersonTab } from "../../src/v2/people/PersonPage";
import { SAMPLE_NOW, sampleSource } from "../../src/v2/people/sample";
import { wordsOf, type PeopleLang } from "../../src/v2/people/words";

const params = new URLSearchParams(location.search);
const one = <T extends string>(name: string, all: readonly T[], dflt: T): T => (all as readonly string[]).includes(params.get(name) ?? "") ? (params.get(name) as T) : dflt;
const lang = one<PeopleLang>("lang", ["en", "ar", "ur"], "en");
const theme = one("theme", ["dark", "light"], "dark");
const platform = one("platform", ["macos", "windows"], "macos");
const page = one("page", ["list", "person", "teach", "first"], "list");
const tab = one<PersonTab>("tab", ["facts", "calls", "documents", "rules"], "facts");
const state = one("state", ["ready", "loading", "failed", "offline"], "ready");
const root = document.documentElement;
root.dataset.theme = theme;
root.style.colorScheme = theme;
root.dataset.platform = platform;
applyTitlebar(titlebarMode(platform, false));
if (platform === "macos") {
  const { x, y } = conf.app.windows[0].trafficLightPosition;
  const strip = document.createElement("div");
  strip.style.cssText = `position: fixed; left: ${x + 1}px; top: ${y - 4}px; z-index: 2147483647; pointer-events: none; display: flex; gap: 8px; direction: ltr;`;
  for (const colour of ["#ff5f57", "#febc2e", "#28c840"]) {
    const light = document.createElement("span");
    light.style.cssText = `width: 12px; height: 12px; border-radius: 50%; background: ${colour};`;
    strip.append(light);
  }
  document.body.append(strip);
}

const NAV: Record<PeopleLang, string[]> = {
  en: ["Record", "Library", "", "Live captions", "Assistant", "Ask", "Activity"],
  ar: ["تسجيل", "المكتبة", "", "الترجمة المباشرة", "المساعد", "اسأل", "النشاط"],
  ur: ["ریکارڈ", "لائبریری", "", "لائیو کیپشنز", "اسسٹنٹ", "پوچھیں", "سرگرمی"],
};
const ICONS = [Icons.RecordIcon, Icons.LibraryIcon, Icons.UsersIcon, Icons.CaptionsIcon, Icons.HeadsetIcon, Icons.AskIcon, Icons.BellIcon];
const source = sampleSource(lang, { empty: page === "first", wait: state === "loading", fail: state === "failed" || state === "offline" ? state : null });
const only = one("only", ["all", "calls", "server"], "all");
if (only === "calls") {
  const all = await source.list();
  source.list = async () => ({ people: [], loose: all.loose, suggestion: null });
}
if (only === "server") {
  delete source.tryIt;
  delete source.addText;
}
const start: PeopleView = page === "person" || page === "teach" ? { page, id: params.get("id") ?? "james" } : { page: "list" };
const said = (what: string) => console.info(`people: ${what}`);

// The app's own menus know English and Urdu; an Arabic page stands in an English app until that is decided.
void setLanguage(lang === "ur" ? "ur" : "en").then(() => {
  root.lang = lang;
  root.dir = lang === "en" ? "ltr" : "rtl";
  ReactDOM.createRoot(document.getElementById("root")!).render(
    <React.StrictMode>
      <div className="el-root" lang={lang} dir={root.dir} data-ready="true" style={{ display: "flex", height: "100vh" }}>
        <div style={{ paddingTop: 40, display: "flex" }}>
          <Sidebar label="App" rail={innerWidth < 1100}>{NAV[lang].map((name, i) => <NavItem key={i} icon={ICONS[i]} label={name || wordsOf(lang).w("title")} current={i === 2} />)}</Sidebar>
        </div>
        <main style={{ flex: 1, minWidth: 0, overflow: "auto", padding: "28px 32px" }}>
          <People lang={lang} source={source} start={start} startTab={tab} now={() => SAMPLE_NOW} onOpenCall={() => said("call window")} onTalk={() => said("talk")}
            onOpenRecording={() => said("recording")} onOpenFile={() => said("file")} />
        </main>
      </div>
    </React.StrictMode>,
  );
});
