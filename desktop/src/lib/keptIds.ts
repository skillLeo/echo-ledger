/** The newest kept of each list. */
const MOST = 300;

/**
 * A list of recordings' ids kept on this computer, the newest last: read once, written at each change. Ids only: a name
 * never goes into the window's store. A broken store is an empty one, and a full one keeps them for this session.
 */
export function keptIds(key: string) {
  let ids: readonly string[] | null = null;
  let quick: ReadonlySet<string> = new Set();
  const take = (next: readonly string[]) => {
    ids = next;
    quick = new Set(next);
    return next;
  };
  const all = (): readonly string[] => {
    if (ids) return ids;
    try {
      const saved: unknown = JSON.parse(window.localStorage.getItem(key) ?? "[]");
      return take(Array.isArray(saved) ? saved.filter((id): id is string => typeof id === "string") : []);
    } catch {
      return take([]);
    }
  };
  return {
    all,
    /** Asked for each row of a list. */
    has: (id: string): boolean => (all(), quick.has(id)),
    keep(next: readonly string[]): void {
      take(next.slice(-MOST));
      try {
        window.localStorage.setItem(key, JSON.stringify(ids));
      } catch {
        // Kept for this session only.
      }
    },
    /** For tests: as after a restart. */
    forget(): void {
      ids = null;
    },
  };
}
