/** The voice's level: bars that move while that side speaks, without drawing anything again. */
export const Bars = ({ side, on }: { side: "me" | "them"; on: boolean }) => <span className="mdf-bars" data-side={side} data-on={on || undefined} aria-hidden="true"><i /><i /><i /></span>;
