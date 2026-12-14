// A storage answer and a Free up space preview for tests and pictures (contract 2.0.0-al): 1.8 GB of a Free plan's 2 GB
// by default, at warning; each test changes what it needs.
import type { FreeUp, FreeUpItem, StorageSpace } from "../lib/ipc";
import { GB, MB } from "../lib/storage";

export function makeSpace(over: Partial<StorageSpace> = {}): StorageSpace {
  return {
    used_bytes: Math.round(1.8 * GB), total_bytes: 2 * GB, free_bytes: Math.round(0.2 * GB), percent: 90, level: "warning", hours_left: 14.6,
    bytes_per_hour: 14 * MB, breakdown: { audio: Math.round(1.5 * GB), screens: 200 * MB, files: 80 * MB, trash: 30 * MB },
    plan: { key: "free", name: "Free", storage_bytes: 2 * GB }, bonus_bytes: 0, addon_bytes: 0, addons_allowed: false, full_device_days: 7,
    levels: { notice: 80, warning: 90, urgent: 95, full: 100 }, text: "", ...over,
  };
}

/** A preview: 12 old recordings (1.1 GB), 2 large imports (300 MB) and a Trash of 4 items (30 MB, for good). */
export function makeFreeUp(over: Partial<FreeUp["items"]> = {}, preview = true): FreeUp {
  const items: FreeUp["items"] = {
    old_audio: { count: 12, bytes: Math.round(1.1 * GB), frees_now: false, permanent: false },
    large_imports: { count: 2, bytes: 300 * MB, frees_now: false, permanent: false },
    empty_trash: { count: 4, bytes: 30 * MB, frees_now: true, permanent: true },
    ...over,
  };
  const all: FreeUpItem[] = [items.old_audio, items.large_imports, items.empty_trash];
  return {
    preview, items, storage: makeSpace(),
    total: { count: all.reduce((s, i) => s + i.count, 0), bytes: all.reduce((s, i) => s + i.bytes, 0) },
  };
}

export const NOTHING: FreeUpItem = { count: 0, bytes: 0, frees_now: false, permanent: false };
