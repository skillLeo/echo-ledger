// The core's sentences for an upload that stopped: each one the window knows by its words stands in the core word for word,
// so a change there can't leave a customer with "could not verify" again.
import { readFileSync } from "node:fs";
import { dirname, join } from "node:path";
import { fileURLToPath } from "node:url";
import { describe, expect, it } from "vitest";
import { uploadFault } from "./uploadFaults";

const core = readFileSync(join(dirname(fileURLToPath(import.meta.url)), "..", "..", "src-tauri", "src", "net", "uploader.rs"), "utf8");
const constant = (name: string) => new RegExp(`pub const ${name}: &str = "([^"]+)";`).exec(core)?.[1] ?? "";

describe("why an upload stopped", () => {
  it("is known by the core's own sentences", () => {
    expect(uploadFault(constant("UNVERIFIABLE"))).toBe("incomplete");
    expect(uploadFault(constant("NOT_THERE"))).toBe("incomplete");
    expect(uploadFault(constant("DELETED_THERE"))).toBe("deleted");
  });

  it("an answer with nothing but a number: too large, or not accepted", () => {
    expect(uploadFault("Server returned 413: Request Entity Too Large")).toBe("too large");
    expect(uploadFault("Server returned 403: <html>Forbidden</html>")).toBe("refused");
    expect(uploadFault("Server returned 400.")).toBe("refused");
  });

  it("a file that is gone from here, in the system's words; anything else is the server's own, written for people", () => {
    expect(uploadFault("I/O error: No such file or directory (os error 2)")).toBe("gone");
    for (const other of ["This file is too large for the server.", "The server did not accept this.", "", null, undefined]) expect(uploadFault(other)).toBeNull();
  });
});
