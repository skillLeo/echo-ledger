/** Text without the marks that only steer its direction, and with single spaces: as somebody reads it.
 *  @param {string} text */
export const plain = (text) => text.replace(/[\u200e\u200f\u061c\u202a-\u202e\u2066-\u2069]/g, "").replace(/\s+/g, " ").trim();
