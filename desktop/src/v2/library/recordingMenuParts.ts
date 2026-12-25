import type { MenuItem } from "../components/Menu";

/**
 * The recording page's own parts of its menu, which the menu around it puts in their places: its organising items, its
 * Export and the formats under it, WhatsApp and For AI. Apart from the Library, so a page that shows a recording alone
 * (its own window) doesn't bring the Library in.
 */
export type RecordingMenuParts = { organise?: MenuItem[]; export?: MenuItem; export_more?: MenuItem[]; whatsapp?: () => void; ai?: () => void };
