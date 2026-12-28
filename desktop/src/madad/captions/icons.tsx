// The caption box's icons, drawn from the design's own paths: outline, one stroke, round ends, the text's colour. Their
// size and stroke stand beside what they belong to, in captions.css and captionBox.css. The captions are also used
// without the window's frame, so they do not take the frame's icons.
const PATHS = {
  check: "M5 12.500l4.500 4.500L19 7.500",
  agreed: "M2.500 12.500 7 17l8.500-8.500M12.500 16l1 1L22 8.500",
  ask: "M4 5.500h16v11h-9L6.500 20v-3.500H4zM8 11h8",
  newest: "M12 5v14M6 13l6 6 6-6",
  noSound: "M4 10v4h3.500L12 18V6L7.500 10zM16 9.500l5 5M21 9.500l-5 5",
  changed: "M4 20h4.500L19 9.500 14.500 5 4 15.500zM12.500 7l4.500 4.500",
  person: "M12 11.500a3.500 3.500 0 1 0 0-7 3.500 3.500 0 0 0 0 7ZM5 19.500c.6-3.200 3.400-5 7-5s6.400 1.800 7 5",
} as const;

export type CaptionIconName = keyof typeof PATHS;

export function CaptionIcon({ name, className }: { name: CaptionIconName; className?: string }) {
  return <svg className={className} viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d={PATHS[name]} /></svg>;
}
