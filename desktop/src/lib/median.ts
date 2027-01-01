/** The usual one: half are less, half are more, so a single odd one changes nothing. Of none: 0. */
export const median = (numbers: readonly number[]): number => {
  if (numbers.length === 0) return 0;
  const sorted = [...numbers].sort((a, b) => a - b);
  const half = sorted.length >> 1;
  return sorted.length % 2 ? sorted[half] : (sorted[half - 1] + sorted[half]) / 2;
};
