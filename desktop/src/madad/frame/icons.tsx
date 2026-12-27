// The call window's icons, drawn from the design's own paths: outline, one stroke, round ends, the text's colour.
const PATHS = {
  folder: "M4 5h5l2 2.5h8.5a1 1 0 0 1 1 1V18a1.5 1.5 0 0 1-1.5 1.5H5A1.5 1.5 0 0 1 3.5 18V5.5A.5.5 0 0 1 4 5ZM9.5 13.5h5",
  down: "M6 9.5l6 6 6-6",
  adjust: "M4 7h9M18 7h2M4 17h2M11 17h9M13 7a2.5 2.5 0 1 0 5 0 2.5 2.5 0 0 0-5 0ZM6 17a2.5 2.5 0 1 0 5 0 2.5 2.5 0 0 0-5 0Z",
  lock: "M6 11h12v9H6zM8.5 11V8a3.5 3.5 0 0 1 7 0v3",
  eye: "M2.5 12s3.5-6.5 9.5-6.5 9.5 6.5 9.5 6.5-3.5 6.5-9.5 6.5S2.5 12 2.5 12ZM12 14.8a2.8 2.8 0 1 0 0-5.6 2.8 2.8 0 0 0 0 5.6Z",
  mini: "M4 5h16v14H4zM12 12.5h5.5v4H12z",
  max: "M5 5h14v14H5z",
  whole: "M14 4h6v6M20 4l-6.5 6.5M10 20H4v-6M4 20l6.5-6.5",
  side: "M3.5 5h17v14h-17zM14 5v14M17 9h.01M17 12h.01",
  close: "M6 6l12 12M18 6 6 18",
  split: "M3.5 5h17v14h-17zM10 5v14",
  column: "M6 4h12v16H6zM9 9h6M9 13h6",
  focus: "M4 9V5h4M20 9V5h-4M4 15v4h4M20 15v4h-4M8 12h8",
  panel: "M3.5 5h17v14h-17zM15 5v14",
  warn: "M12 9v4.5M12 17h.01M10.3 4 2.3 18a2 2 0 0 0 1.7 3h16a2 2 0 0 0 1.7-3l-8-14a2 2 0 0 0-3.4 0Z",
  say: "M4 5.5h16v11h-9L6.5 20v-3.5H4zM8 11h8",
  mic: "M12 3a3 3 0 0 0-3 3v5.5a3 3 0 0 0 6 0V6a3 3 0 0 0-3-3ZM5.5 11.5a6.5 6.5 0 0 0 13 0M12 18v3",
  speaker: "M11 5 6.5 9H3.5v6h3L11 19zM15 9a4.2 4.2 0 0 1 0 6M17.8 6.2a8.2 8.2 0 0 1 0 11.6",
  micOff: "M9 9.5v2a3 3 0 0 0 5 2.2M15 9.5V6a3 3 0 0 0-5.8-1M5.5 11.5a6.5 6.5 0 0 0 10.8 4.9M18.2 13.3a6.5 6.5 0 0 0 .3-1.8M12 18v3M4 3.5l16 17",
  speakerOff: "M11 5 6.5 9H3.5v6h3L11 19zM15.5 9.5l5 5M20.5 9.5l-5 5",
  languages: "M4 6h9M8.5 4v2M11 6c-.8 3.7-3.2 6.4-6.5 8M6 9.5c1.2 2.1 3 3.6 5.5 4.5M12 20l4.2-10L20.5 20M13.5 16.5h5.5",
  captions: "M3.5 5.5h17v13h-17zM7 14.5h4M13.5 14.5H17M7 10.5h2.5M12 10.5h5",
  screen: "M3.5 5h17v11.5h-17zM8.5 20h7M12 16.5V20",
  mark: "M6.5 4h11v16.5L12 16.7l-5.5 3.8z",
  readBack: "M2.5 12.5 7 17l8.5-8.5M12.5 16l1 1L22 8.5",
  play: "M7.5 5v14l11.5-7z",
  pause: "M8.5 5.5v13M15.5 5.5v13",
  stop: "M6.5 6.5h11v11h-11z",
  start: "M12 17a5 5 0 1 0 0-10 5 5 0 0 0 0 10Z",
  check: "M5 12.5l4.5 4.5L19 7.5",
  clock: "M12 21.5a9.5 9.5 0 1 0 0-19 9.5 9.5 0 0 0 0 19ZM12 7v5l3.2 2",
  team: "M9 11.5a3.5 3.5 0 1 0 0-7 3.5 3.5 0 0 0 0 7ZM2.5 20a6.5 6.5 0 0 1 13 0M16 5a3.5 3.5 0 0 1 0 6.5M18 14.5a6.5 6.5 0 0 1 3.5 5.5",
  chat: "M4 20l1.3-3.9A8 8 0 1 1 8.3 19z",
  more: "M6 12h.01M12 12h.01M18 12h.01",
  again: "M4.5 12a7.5 7.5 0 0 1 13-5l2 2M19.5 4.5V9H15M19.5 12a7.5 7.5 0 0 1-13 5l-2-2M4.5 19.5V15H9",
  copy: "M8.5 8.5h11v11h-11zM15.5 8.5V5a.5.5 0 0 0-.5-.5H5a.5.5 0 0 0-.5.5v10a.5.5 0 0 0 .5.5h3.5",
  doc: "M14 3H6.5A1.5 1.5 0 0 0 5 4.5v15A1.5 1.5 0 0 0 6.5 21h11a1.5 1.5 0 0 0 1.5-1.5V8zM14 3v5h5M8.5 13h7M8.5 17h4",
} as const;

export type FrameIconName = keyof typeof PATHS;

/** One icon from its path: the one place that draws, for the frame's icons and the cards'. */
export const Drawn = ({ d, name, className }: { d: string; name?: string; className: string }) => (
  <svg className={className} data-icon={name} viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d={d} /></svg>
);

export const FrameIcon = ({ name, turns = false }: { name: FrameIconName; /** Points along the reading direction. */ turns?: boolean }) => (
  <Drawn d={PATHS[name]} name={name} className={`mdf-icon${turns ? " mdf-icon--turns" : ""}`} />
);

/** The assistant's mark. */
export function AssistantMark() {
  return (
    <span className="mdf-mark" aria-hidden="true">
      <svg viewBox="0 0 24 24" focusable="false"><path d="M15.5 9.2a3.4 3.4 0 1 0-3.2 4.9c2.2 0 3.5-1.7 3.5-4M12.3 14.1H8.7c-1.5 0-2.2 1-2.2 2.6V19" /></svg>
    </span>
  );
}

/** How loud a piece of sound is from its start to its end, as wide as its place; without levels one flat line. What was played is marked. */
export function SoundWave({ levels = [], played = 0, className }: { /** Each from 0 to 1. */ levels?: readonly number[]; /** From 0 to 1. */ played?: number; className?: string }) {
  return (
    <svg className={className} viewBox="0 0 24 24" preserveAspectRatio="none" aria-hidden="true" focusable="false">
      {levels.length
        ? levels.map((level, n) => { const x = ((n + 0.5) / levels.length) * 24; const half = Math.max(1, level * 11); return <line key={n} data-played={x <= played * 24 || undefined} x1={x} x2={x} y1={12 - half} y2={12 + half} />; })
        : <><line x1="0.25" x2="23.75" y1="12" y2="12" />{played > 0 && <line data-played x1="0.25" x2={0.25 + played * 23.5} y1="12" y2="12" />}</>}
    </svg>
  );
}
