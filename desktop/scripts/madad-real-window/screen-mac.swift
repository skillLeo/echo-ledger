// What the real-window tests do to a Mac's screen, on a machine of GitHub's:
//   screen-mac modes                     the sizes this screen can have, as [[width, height], …]
//   screen-mac set <width> <height>      gives it that size
//   screen-mac shared <process id>       takes a picture of the whole screen in each way the system has, and counts
//
// The screen is counted in memory, never saved, never printed, and the test refuses to start outside GitHub (the owner's
// screen is never read). What is printed are shares of colours: of a paper of one colour behind everything, of a small window
// of another colour that anybody may see, and of what stands where the call window is.
import AppKit
import ScreenCaptureKit

func fail(_ words: String) -> Never {
    FileHandle.standardError.write((words + "\n").data(using: .utf8)!)
    exit(2)
}
let environment = ProcessInfo.processInfo.environment
guard environment["GITHUB_ACTIONS"] == "true", environment["RUNNER_ENVIRONMENT"] == "github-hosted" else {
    fail("This reads the whole screen and changes its size: it runs on a machine of GitHub's only.")
}
func tell(_ value: Any) {
    print(String(data: try! JSONSerialization.data(withJSONObject: value, options: [.sortedKeys]), encoding: .utf8)!)
}

let screen = CGMainDisplayID()

// ---- its size

func modes() -> [CGDisplayMode] {
    (CGDisplayCopyAllDisplayModes(screen, nil) as? [CGDisplayMode] ?? []).filter { $0.isUsableForDesktopGUI() }
}
func setSize(_ width: Int, _ height: Int) {
    guard let mode = modes().first(where: { $0.width == width && $0.height == height }) else { fail("This screen has no size \(width) × \(height).") }
    var change: CGDisplayConfigRef?
    guard CGBeginDisplayConfiguration(&change) == .success, CGConfigureDisplayWithDisplayMode(change, screen, mode, nil) == .success,
          CGCompleteDisplayConfiguration(change, .forSession) == .success else { fail("The screen did not take the size \(width) × \(height).") }
    tell([CGDisplayPixelsWide(screen), CGDisplayPixelsHigh(screen)])
}

// ---- who sees the window

typealias Colour = (r: Int, g: Int, b: Int)
let paper: Colour = (230, 20, 160)
let open: Colour = (20, 200, 40)

enum Ours {
    /// A plain window of ours in one colour.
    @MainActor static func plain(_ frame: NSRect, _ colour: Colour, _ level: NSWindow.Level) -> NSWindow {
        let window = NSWindow(contentRect: frame, styleMask: .borderless, backing: .buffered, defer: false)
        window.backgroundColor = NSColor(srgbRed: CGFloat(colour.r) / 255, green: CGFloat(colour.g) / 255, blue: CGFloat(colour.b) / 255, alpha: 1)
        window.level = level
        window.ignoresMouseEvents = true
        window.hasShadow = false
        window.sharingType = .readOnly
        window.orderFrontRegardless()
        return window
    }
}

/// The call window of this program: on top of the others and never smaller than 800 × 500 (`overlay/call/place.rs`).
func callWindow(_ process: Int) -> CGRect? {
    let all = CGWindowListCopyWindowInfo(.optionOnScreenOnly, kCGNullWindowID) as? [[String: Any]] ?? []
    for one in all where one[kCGWindowOwnerPID as String] as? Int == process && (one[kCGWindowLayer as String] as? Int ?? 0) > 0 {
        if let bounds = CGRect(dictionaryRepresentation: one[kCGWindowBounds as String] as! CFDictionary), bounds.width >= 800, bounds.height >= 500 { return bounds }
    }
    return nil
}

/// A picture as plain numbers, one point of the screen each. It lives in this program's memory only.
struct Pixels {
    let width: Int, height: Int
    var bytes: [UInt8]
    init(_ image: CGImage, _ size: CGSize) {
        (width, height) = (Int(size.width), Int(size.height))
        bytes = [UInt8](repeating: 0, count: width * height * 4)
        let space = CGColorSpace(name: CGColorSpace.sRGB)!
        let context = CGContext(data: &bytes, width: width, height: height, bitsPerComponent: 8, bytesPerRow: width * 4, space: space, bitmapInfo: CGImageAlphaInfo.noneSkipLast.rawValue)!
        context.interpolationQuality = .none
        context.draw(image, in: CGRect(origin: .zero, size: size))
    }
    /// The share of `colour` in `part` (all of it but `without`), and the share of the most common colour.
    func share(_ part: CGRect, of colour: Colour, without: [CGRect] = []) -> (colour: Double, one: Double) {
        var (all, hits, kinds) = (0, 0, [Int: Int]())
        for y in stride(from: max(0, Int(part.minY)), to: min(height, Int(part.maxY)), by: 3) {
            for x in stride(from: max(0, Int(part.minX)), to: min(width, Int(part.maxX)), by: 3) where !without.contains(where: { $0.contains(CGPoint(x: x, y: y)) }) {
                let at = (y * width + x) * 4
                let (r, g, b) = (Int(bytes[at]), Int(bytes[at + 1]), Int(bytes[at + 2]))
                all += 1
                if abs(r - colour.r) + abs(g - colour.g) + abs(b - colour.b) < 90 { hits += 1 }
                kinds[(r / 24) << 16 | (g / 24) << 8 | b / 24, default: 0] += 1
            }
        }
        return all == 0 ? (0, 0) : (Double(hits) / Double(all), Double(kinds.values.max() ?? 0) / Double(all))
    }
}

func shared(_ process: Int) async {
    let app = await NSApplication.shared
    await MainActor.run { _ = app.setActivationPolicy(.accessory) }
    guard let call = callWindow(process) else { fail("The call window is not on the screen.") }
    let whole = CGDisplayBounds(screen)
    // The corner farthest from the call window, and so far from the edges that no bar of the system lies on it.
    let size = CGSize(width: 160, height: 90)
    let corners = [whole.minX + 40, whole.maxX - 40 - size.width].flatMap { x in [whole.minY + 60, whole.maxY - 120 - size.height].map { y in CGRect(origin: CGPoint(x: x, y: y), size: size) } }
    guard let small = corners.first(where: { !$0.intersects(call.insetBy(dx: -10, dy: -10)) }) else { fail("There is no room beside the call window.") }
    let windows = await MainActor.run { () -> [NSWindow] in
        // AppKit counts from below.
        let flipped = { (r: CGRect) in NSRect(x: r.minX, y: whole.maxY - r.maxY, width: r.width, height: r.height) }
        return [Ours.plain(flipped(whole), paper, .normal), Ours.plain(flipped(small), open, .floating)]
    }
    try? await Task.sleep(nanoseconds: 1_500_000_000)

    var pictures: [[String: Any]] = []
    let count = { (way: String, image: CGImage) in
        let pixels = Pixels(image, whole.size)
        let window = pixels.share(call.insetBy(dx: 12, dy: 12), of: paper)
        let round2 = { (n: Double) in (n * 1000).rounded() / 1000 }
        // Without the menu bar and the Dock.
        let middle = whole.insetBy(dx: 0, dy: 110)
        pictures.append(["way": way, "paper": round2(window.colour), "one": round2(window.one), "control": round2(pixels.share(small.insetBy(dx: 6, dy: 6), of: open).colour),
                         "around": round2(pixels.share(middle, of: paper, without: [call.insetBy(dx: -40, dy: -40), small.insetBy(dx: -4, dy: -4)]).colour)])
    }
    do {
        let content = try await SCShareableContent.excludingDesktopWindows(false, onScreenWindowsOnly: true)
        guard let display = content.displays.first(where: { $0.displayID == screen }) else { throw NSError(domain: "no display", code: 1) }
        let how = SCStreamConfiguration()
        (how.width, how.height, how.showsCursor) = (Int(whole.width), Int(whole.height), false)
        count("ScreenCaptureKit", try await SCScreenshotManager.captureImage(contentFilter: SCContentFilter(display: display, excludingWindows: []), configuration: how))
    } catch {
        pictures.append(["way": "ScreenCaptureKit", "why": "\((error as NSError).domain) \((error as NSError).code)"])
    }
    // The way of older programs. Newer SDKs no longer name it, the system still has it.
    typealias Old = @convention(c) (CGRect, UInt32, UInt32, UInt32) -> Unmanaged<CGImage>?
    if let found = dlsym(UnsafeMutableRawPointer(bitPattern: -2), "CGWindowListCreateImage"), let image = unsafeBitCast(found, to: Old.self)(.infinite, 1, 0, 0)?.takeRetainedValue() {
        count("CGWindowListCreateImage", image)
    } else {
        pictures.append(["way": "CGWindowListCreateImage", "why": "it gives no picture"])
    }
    await MainActor.run { windows.forEach { $0.close() } }
    tell(pictures)
    exit(0)
}

let given = CommandLine.arguments
switch given.dropFirst().first {
case "modes": tell(modes().map { [$0.width, $0.height] })
case "set" where given.count == 4: setSize(Int(given[2]) ?? 0, Int(given[3]) ?? 0)
case "shared" where given.count == 3:
    Task { await shared(Int(given[2]) ?? 0) }
    NSApplication.shared.run()
default: fail("screen-mac modes | set <width> <height> | shared <process id>")
}
