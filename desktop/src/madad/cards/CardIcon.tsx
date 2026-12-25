// The cards' own icons, drawn from the design's paths like the frame's: outline, one stroke, the text's colour.
const PATHS = {
  warn: "M12 9v4.5M12 17h.01M10.3 4 2.3 18a2 2 0 0 0 1.7 3h16a2 2 0 0 0 1.7-3l-8-14a2 2 0 0 0-3.4 0Z",
  unsure: "M12 21.5a9.5 9.5 0 1 0 0-19 9.5 9.5 0 0 0 0 19ZM9.4 9.5a2.7 2.7 0 1 1 4 2.4c-.9.5-1.4 1-1.4 2.1M12 17h.01",
  sun: "M12 16a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM12 3v1.500M12 19.500V21M3 12h1.500M19.500 12H21M5.600 5.600l1.100 1.100M17.300 17.300l1.100 1.100M5.600 18.400l1.100-1.100M17.300 6.700l1.100-1.100",
  agreed: "M2.5 12.5 7 17l8.5-8.5M12.5 16l1 1L22 8.500",
  say: "M4 5.5h16v11h-9L6.5 20v-3.5H4zM8 11h8",
  phone: "M5 4h4l1.500 5-2 1.500a12 12 0 0 0 5 5l1.500-2 5 1.500v4a1.500 1.500 0 0 1-1.600 1.500A16 16 0 0 1 3.500 5.600 1.500 1.500 0 0 1 5 4Z",
  clock: "M12 21.5a9.5 9.5 0 1 0 0-19 9.5 9.5 0 0 0 0 19ZM12 7v5l3.2 2",
  doc: "M6 3h8l4 4v14H6zM13.500 3v4.500H18M9 12h6M9 16h6",
  calendar: "M4 6h16v14H4zM4 10.500h16M8.500 3.500V7M15.500 3.500V7",
  globe: "M12 21.5a9.5 9.5 0 1 0 0-19 9.5 9.5 0 0 0 0 19ZM2.500 12h19M12 2.500c5 5.500 5 13.500 0 19M12 2.500c-5 5.500-5 13.500 0 19",
  person: "M12 11.500a4 4 0 1 0 0-8 4 4 0 0 0 0 8ZM4.500 20.500a7.500 7.500 0 0 1 15 0",
  lock: "M6 11h12v9H6zM8.5 11V8a3.500 3.500 0 0 1 7 0v3",
} as const;

export type CardIconName = keyof typeof PATHS;

export const CardIcon = ({ name }: { name: CardIconName }) => (
  <svg className="mdc-icon" data-icon={name} viewBox="0 0 24 24" aria-hidden="true" focusable="false">
    <path d={PATHS[name]} />
  </svg>
);
