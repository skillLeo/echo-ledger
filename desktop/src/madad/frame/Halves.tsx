/** The words of a sign in the narrow window: two lines, broken where both are about as long. A button is as wide as its longest line, and
 *  words that break by themselves would leave a gap beside them. In a wide window the break is not there (frame.css). */
export function Halves({ children: text }: { children: string }) {
  const words = text.split(" ");
  const lines = (at: number) => [words.slice(0, at).join(" "), words.slice(at).join(" ")];
  const longest = (at: number) => Math.max(...lines(at).map((line) => line.length));
  if (words.length < 2) return text;
  const [first, second] = lines(words.slice(1).reduce((best, _, i) => (longest(i + 1) < longest(best) ? i + 1 : best), 1));
  return <>{first} <br />{second}</>;
}
