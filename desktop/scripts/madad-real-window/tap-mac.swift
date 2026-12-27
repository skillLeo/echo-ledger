// The computer's sound as the app takes it on a Mac (src-tauri/src/audio/platform/macos.rs, open_stream): a tap of every program,
// and the microphone, in one private device. No sound is kept, only counted. tap-mac.mjs starts it and reads what it says.
//   TapLook <orders file> <seconds> <kind>     one line of JSON four times a second, and one for each order
//   TapLook --opens <times> <what> [every ms]   opens and closes so often, and says how long each step took: {"try": 1, "ms": [{…}]}, or in
//                                              which step it still is after 10 s: {"try": 1, "hangs": ["start"]}. "alone": one tap;
//                                              "inside": a second one while the first one runs in this program; "together": both at
//                                              the same moment. With "every" each try begins at such a moment of the clock, so that
//                                              two programs open together. "rescue": one tap; when it is not open after 5 s, the
//                                              microphone alone in the same program, and whether that goes on when the tap comes back
//   TapLook --stop <ms> <process,process,…>    those programs stand still for so long: {"stopped": ms}
//   TapLook --tone <device's name> <seconds> [loud]   a steady tone into that sound card, whatever the default one is (loud: 0.2 of all
//                                              it can); it says each time when the card itself stood still: {"at": ms by the clock, "jump": ms}
//   TapLook --words <device's name> <seconds> <orders file>   nothing into that card, and for each new line of the file, a number, a
//                                              sound of so many ms: {"at": ms by the clock, "word": ms}
// kind: "app" as the app records; "heals" the same, and it closes and makes a new tap and device by itself a tenth of a second after
// the last jump of 20 ms or more in the blocks' own clock, at most once in 2 s. The app closes and opens in the same way, but only when
// the sound came back broken, and not so often (src-tauri/src/audio/sound_stops.rs). "nodrift" the tap without drift compensation;
// "mic" the microphone without a tap; "nomic" the tap and the loudspeaker alone, and it waits for no sound, as the app's second tap; "noauto" the device does not wait for a sound; "beside" a way that the app does not take: the new ones, which wait for no sound, run
// beside the old ones for 350 ms before those go.
// Orders, one a line: "io" the same device is stopped and started; "device" a new device on the same tap; "all" a new tap and device;
// "beside" the same, before the old ones go.
import AudioToolbox
import CoreAudio
import Foundation

setvbuf(stdout, nil, _IOLBF, 0)
let words = CommandLine.arguments
let clock = { Double(DispatchTime.now().uptimeNanoseconds) / 1e6 }
func say(_ what: [String: Any]) {
    let text = try! JSONSerialization.data(withJSONObject: what, options: [.sortedKeys])
    print(String(data: text, encoding: .utf8)!)
}

if words.count > 3, words[1] == "--stop" {
    let ids = words[3].split(separator: ",").compactMap { pid_t($0) }.filter { $0 > 1 }
    // Whatever happens, they go on again.
    signal(SIGTERM, SIG_IGN); signal(SIGINT, SIG_IGN)
    let from = clock()
    ids.forEach { kill($0, SIGSTOP) }
    usleep(UInt32(words[2])! * 1000)
    ids.forEach { kill($0, SIGCONT) }
    say(["stopped": (clock() - from).rounded()])
    exit(0)
}

let date = { (Date().timeIntervalSince1970 * 1000).rounded() }
/// The sound card of that name.
func card(_ name: String) -> AudioObjectID {
    var (place, size) = (AudioObjectPropertyAddress(mSelector: kAudioHardwarePropertyDevices, mScope: kAudioObjectPropertyScopeGlobal, mElement: kAudioObjectPropertyElementMain), UInt32(0))
    AudioObjectGetPropertyDataSize(AudioObjectID(kAudioObjectSystemObject), &place, 0, nil, &size)
    var all = [AudioObjectID](repeating: 0, count: Int(size) / 4)
    AudioObjectGetPropertyData(AudioObjectID(kAudioObjectSystemObject), &place, 0, nil, &size, &all)
    guard let found = all.first(where: { text($0, kAudioObjectPropertyName) == name }) else { say(["error": "no \(name)"]); exit(1) }
    return found
}

if words.count > 4, words[1] == "--words" {
    let card = card(words[2])
    let rate = read(card, kAudioDevicePropertyNominalSampleRate, 48_000.0)
    let queue = DispatchQueue(label: "words")
    var (io, waiting, long, gone) = (nil as AudioDeviceIOProcID?, [Int](), 0, 0)
    // A program in a call plays silence while nobody speaks: the card runs all the time.
    let made = AudioDeviceCreateIOProcIDWithBlock(&io, card, queue) { _, _, _, output, _ in
        if gone >= long, !waiting.isEmpty {
            (long, gone) = (Int(Double(waiting.removeFirst()) * rate / 1000), 0)
            say(["at": date(), "word": (Double(long) * 1000 / rate).rounded()])
        }
        var most = 0
        for one in UnsafeMutableAudioBufferListPointer(output) {
            guard let data = one.mData?.assumingMemoryBound(to: Float.self) else { continue }
            let sides = max(1, Int(one.mNumberChannels)), all = Int(one.mDataByteSize) / 4 / sides
            most = max(most, all)
            for frame in 0..<all {
                // It comes and goes within 10 ms, as a voice does.
                let edge = min(1, Double(min(gone + frame, long - gone - frame)) / (rate / 100))
                let sound = gone + frame < long ? Float(0.3 * edge * sin(2 * .pi * 440 * Double(gone + frame) / rate)) : 0
                for side in 0..<sides { data[frame * sides + side] = sound }
            }
        }
        gone = min(long, gone + most)
    }
    say(["words": made == 0 && AudioDeviceStart(card, io) == 0, "rate": rate])
    var done = 0
    let until = clock() + Double(words[3])! * 1000
    while clock() < until {
        usleep(5_000)
        let orders = ((try? String(contentsOfFile: words[4], encoding: .utf8)) ?? "").split(separator: "\n").compactMap { Int($0) }
        let new = Array(orders.dropFirst(done))
        done = orders.count
        if !new.isEmpty { queue.sync { waiting += new } }
    }
    exit(0)
}

if words.count > 3, words[1] == "--tone" {
    let card = card(words[2])
    let rate = read(card, kAudioDevicePropertyNominalSampleRate, 48_000.0)
    var (io, next) = (nil as AudioDeviceIOProcID?, -1.0)
    let loud = words.count > 4 ? Double(words[4])! : 0.2
    // Quieter and higher than the other tone, which the tap hears together with this one: they never put each other out.
    // By the card's own count of frames, so that the tone goes on where it belongs after a stop.
    let made = AudioDeviceCreateIOProcIDWithBlock(&io, card, DispatchQueue(label: "tone")) { _, _, _, output, time in
        let sample = time.pointee.mSampleTime
        if next >= 0, abs(sample - next) * 1000 >= 3 * rate { say(["at": date(), "jump": ((sample - next) * 1000 / rate).rounded()]) }
        for one in UnsafeMutableAudioBufferListPointer(output) {
            guard let data = one.mData?.assumingMemoryBound(to: Float.self) else { continue }
            let sides = max(1, Int(one.mNumberChannels))
            next = sample + Double(Int(one.mDataByteSize) / 4 / sides)
            for at in 0..<Int(one.mDataByteSize) / 4 { data[at] = Float(loud * sin(2 * .pi * 660 * (time.pointee.mSampleTime + Double(at / sides)) / rate)) }
        }
    }
    say(["tone": made == 0 && AudioDeviceStart(card, io) == 0, "rate": rate])
    sleep(UInt32(words[3])!)
    exit(0)
}

func address(_ what: AudioObjectPropertySelector) -> AudioObjectPropertyAddress { AudioObjectPropertyAddress(mSelector: what, mScope: kAudioObjectPropertyScopeGlobal, mElement: kAudioObjectPropertyElementMain) }
func read<T: BitwiseCopyable>(_ object: AudioObjectID, _ what: AudioObjectPropertySelector, _ none: T) -> T {
    var (place, value, size) = (address(what), none, UInt32(MemoryLayout<T>.size))
    return withUnsafeMutablePointer(to: &value) { AudioObjectGetPropertyData(object, &place, 0, nil, &size, $0) } == 0 ? value : none
}
func uid(_ device: AudioObjectID) -> String { text(device, kAudioDevicePropertyDeviceUID) }
func text(_ device: AudioObjectID, _ what: AudioObjectPropertySelector) -> String {
    var (place, value, size) = (address(what), nil as Unmanaged<CFString>?, UInt32(MemoryLayout<CFString?>.size))
    return AudioObjectGetPropertyData(device, &place, 0, nil, &size, &value) == 0 ? (value?.takeRetainedValue() as String? ?? "") : ""
}
let system = AudioObjectID(kAudioObjectSystemObject)
func ourselves() -> AudioObjectID? {
    var (place, pid, found, size) = (address(kAudioHardwarePropertyTranslatePIDToProcessObject), getpid(), AudioObjectID(0), UInt32(4))
    return AudioObjectGetPropertyData(system, &place, 4, &pid, &size, &found) == 0 && found != 0 ? found : nil
}

/// What a quarter of a second of blocks was like. `sound`: where in the last block with silence the sound stood, as [from, to] frames.
struct Look {
    var blocks = 0, frames = 0, silent = 0, micSilent = 0, partly = 0, whole = 0, jumps = 0, overloads = 0, short = 0
    var jumped = 0.0, longest = 0.0, sound: [Int] = [], sizes = Set<Int>()
}
let queue = DispatchQueue(label: "com.echoledger.audio.io")
var look = Look(), lastSample = -1.0, lastFrames = 0, lastAt = 0.0, jumpedAt = 0.0, healedAt = 0.0
/// Whose blocks are counted. A device that starts beside another one takes over so long after its first block.
var counted = 0, waiting = 0, cameAt = 0.0
let overlap = 350.0
let quiet: Float = 1.0 / 65_536

final class Capture {
    var tap = AudioObjectID(0), device = AudioObjectID(0), io: AudioDeviceIOProcID?
    let kind: String, number: Int
    var tapUid = ""
    init(_ kind: String, _ number: Int) { self.kind = kind; self.number = number }

    func check(_ status: OSStatus, _ what: String) { if status != 0 { say(["error": "\(what): \(status)"]); exit(1) } }
    func makeTap() {
        if kind == "mic" { return }
        let about = CATapDescription(stereoGlobalTapButExcludeProcesses: ourselves().map { [$0] } ?? [])
        about.isPrivate = true
        tapUid = about.uuid.uuidString
        check(AudioHardwareCreateProcessTap(about, &tap), "tap")
    }
    func makeDevice() {
        let output = uid(read(system, kAudioHardwarePropertyDefaultOutputDevice, AudioObjectID(0)))
        let input = uid(read(system, kAudioHardwarePropertyDefaultInputDevice, AudioObjectID(0)))
        var parts: [[String: Any]] = [[kAudioSubDeviceUIDKey: output]]
        if kind != "nomic", !input.isEmpty, input != output { parts.append([kAudioSubDeviceUIDKey: input, kAudioSubDeviceDriftCompensationKey: true]) }
        var about: [String: Any] = [
            kAudioAggregateDeviceUIDKey: UUID().uuidString, kAudioAggregateDeviceNameKey: "TapLook", kAudioAggregateDeviceMainSubDeviceKey: output,
            kAudioAggregateDeviceIsPrivateKey: true, kAudioAggregateDeviceIsStackedKey: false, kAudioAggregateDeviceTapAutoStartKey: !["noauto", "nomic", "mic"].contains(kind),
            kAudioAggregateDeviceSubDeviceListKey: parts,
            kAudioAggregateDeviceTapListKey: [[kAudioSubTapUIDKey: tapUid, kAudioSubTapDriftCompensationKey: kind != "nodrift"]],
        ]
        if kind == "mic" { about[kAudioAggregateDeviceTapListKey] = nil }
        check(AudioHardwareCreateAggregateDevice(about as CFDictionary, &device), "device")
        var over = address(kAudioDeviceProcessorOverload)
        AudioObjectAddPropertyListenerBlock(device, &over, queue) { _, _ in look.overloads += 1 }
        let form: AudioStreamBasicDescription = read(tap, kAudioTapPropertyFormat, AudioStreamBasicDescription())
        say(["opened": kind, "devices": parts.count, "rate": read(device, kAudioDevicePropertyNominalSampleRate, 0.0), "tapRate": form.mSampleRate, "tapSides": Int(form.mChannelsPerFrame),
             "block": Int(read(device, kAudioDevicePropertyBufferFrameSize, UInt32(0))), "oursLeftOut": ourselves() != nil])
    }
    func start(beside: Bool = false) {
        queue.sync { if beside { (waiting, cameAt) = (number, 0) } else { counted = number; lastSample = -1 } }
        let mine = number
        check(AudioDeviceCreateIOProcIDWithBlock(&io, device, queue) { _, input, time, _, _ in
            if mine == waiting {
                if cameAt == 0 { cameAt = clock() }
                if clock() >= cameAt + overlap { (counted, waiting, lastSample) = (mine, 0, -1) }
            }
            guard mine == counted else { return }
            let list = UnsafeMutableAudioBufferListPointer(UnsafeMutablePointer(mutating: input))
            guard let last = list.last, let first = list.first else { return }
            // The frames of a block that are silent on every side of it, and the first and last one with sound.
            func count(_ one: AudioBuffer) -> (Int, Int, Int, Int) {
                let sides = max(1, Int(one.mNumberChannels)), all = Int(one.mDataByteSize) / 4 / sides
                guard let data = one.mData?.assumingMemoryBound(to: Float.self) else { return (0, 0, -1, -1) }
                var (silent, from, to) = (0, -1, -1)
                for frame in 0..<all {
                    if (0..<sides).allSatisfy({ abs(data[frame * sides + $0]) <= quiet }) { silent += 1 } else { if from < 0 { from = frame }; to = frame }
                }
                return (all, silent, from, to)
            }
            let (all, silent, from, to) = count(last)
            let (micAll, micSilent, _, _) = count(first)
            let now = clock()
            look.blocks += 1; look.frames += all; look.silent += silent; look.micSilent += micSilent; look.sizes.insert(all)
            if all < micAll { look.short += 1 }
            // A tone has an exact zero now and then, never eight of them in one block.
            if silent >= 8 { if silent == all { look.whole += 1 } else { look.partly += 1; look.sound = [from, to] } }
            if lastAt > 0 { look.longest = max(look.longest, now - lastAt) }
            let sample = time.pointee.mSampleTime
            if lastSample >= 0, abs(sample - lastSample - Double(lastFrames)) > 0.5 {
                let jump = sample - lastSample - Double(lastFrames)
                look.jumps += 1; look.jumped += jump
                if abs(jump) >= 960 { jumpedAt = now }
            }
            (lastSample, lastFrames, lastAt) = (sample, micAll, now)
        }, "sound")
        check(AudioDeviceStart(device, io), "start")
    }
    func stop() { AudioDeviceStop(device, io); if let io { AudioDeviceDestroyIOProcID(device, io) } }
    func dropDevice() { AudioHardwareDestroyAggregateDevice(device) }
    func dropTap() { AudioHardwareDestroyProcessTap(tap) }
    func obey(_ order: String) {
        let from = clock()
        stop()
        if order != "io" { dropDevice() }
        if order == "all" { dropTap(); makeTap() }
        if order != "io" { makeDevice() }
        start()
        say(["done": order, "ms": (clock() - from).rounded()])
    }
}

/// One tap and device from the making to the first block, step by step.
final class Opening {
    let capture: Capture, begun = clock(), first = DispatchSemaphore(value: 0), lock = NSLock()
    private var now = "tap", took: [String: Double] = [:], came = 0
    var blocks: Int { lock.withLock { came } }
    init(_ kind: String) { capture = Capture(kind, 0) }
    var step: String { lock.withLock { now } }
    var times: [String: Double] { lock.withLock { took } }
    private func next(_ step: String) { lock.withLock { took[now] = (clock() - begun).rounded(); now = step } }
    func open() {
        capture.makeTap(); next("device")
        capture.makeDevice(); next("sound")
        capture.check(AudioDeviceCreateIOProcIDWithBlock(&capture.io, capture.device, DispatchQueue(label: "opening")) { [self] _, _, _, _, _ in
            if lock.withLock({ came += 1; return came == 1 }) { first.signal() }
        }, "sound")
        next("start")
        capture.check(AudioDeviceStart(capture.device, capture.io), "start"); next("block")
        // Without a first block there is no time for it.
        if first.wait(timeout: .now() + 5) == .success { next("open") }
    }
    func close() {
        lock.withLock { now = "close" }
        capture.stop(); capture.dropDevice(); capture.dropTap()
    }
}
if words.count > 3, words[1] == "--opens" {
    let every = words.count > 4 ? Double(words[4])! : 0
    /// All of them at the same moment, each on a thread of its own. False: one never came back.
    func watched(_ number: Int, _ some: [Opening], closes: Bool) {
        let (all, from) = (DispatchGroup(), clock())
        for one in some {
            all.enter()
            Thread { one.open(); if closes { usleep(200_000); one.close() }; all.leave() }.start()
        }
        if all.wait(timeout: .now() + 10) == .success { return say(["try": number, "ms": some.map(\.times)]) }
        say(["try": number, "hangs": some.map(\.step)])
        let back = all.wait(timeout: .now() + 170) == .success
        say(["try": number, "back": back, "after": (clock() - from).rounded()])
        if !back { exit(3) }
    }
    let steady = Opening("app")
    say(["ready": Int(getpid())])
    if words[3] == "rescue" {
        func start(_ one: Opening) -> DispatchGroup {
            let group = DispatchGroup()
            group.enter()
            Thread { one.open(); group.leave() }.start()
            return group
        }
        let (from, tap) = (clock(), start(steady))
        if tap.wait(timeout: .now() + 5) == .success { say(["rescue": "not needed", "ms": steady.times]); exit(0) }
        say(["stuck": steady.step])
        let mic = Opening("mic")
        if start(mic).wait(timeout: .now() + 10) == .success { say(["mic": mic.times]) } else { say(["micHangs": mic.step]) }
        let back = tap.wait(timeout: .now() + 165) == .success
        let (after, blocks) = ((clock() - from).rounded(), mic.blocks)
        usleep(1_000_000)
        say(["rescued": back, "after": after, "micBlocks": blocks, "micGoesOn": mic.blocks - blocks])
        exit(0)
    }
    if words[3] == "inside" { watched(0, [steady], closes: false) }
    for number in 1...Int(words[2])! {
        if every > 0 { usleep(UInt32((every - date().truncatingRemainder(dividingBy: every)) * 1000)) }
        watched(number, words[3] == "inside" ? [Opening("nomic")] : words[3] == "together" ? [Opening("app"), Opening("nomic")] : [Opening("app")], closes: true)
    }
    if words[3] == "inside" { steady.close() }
    say(["over": Int(words[2])!])
    exit(0)
}

guard words.count > 3, let seconds = Double(words[2]) else { say(["error": "what for?"]); exit(2) }
var capture = Capture(words[3], 1)
/// A new tap and device beside the running ones. They have two seconds, else all stays as it was.
func beside() {
    let from = clock()
    let new = Capture("noauto", capture.number + 1)
    new.makeTap(); new.makeDevice(); new.start(beside: true)
    let open = clock()
    while queue.sync(execute: { waiting }) != 0, clock() < open + 2000 { usleep(1000) }
    let came = queue.sync { () -> Bool in let came = waiting == 0; waiting = 0; return came }
    let old = came ? capture : new
    old.stop(); old.dropDevice(); old.dropTap()
    if came { capture = new }
    say(["done": "beside", "ms": (clock() - from).rounded(), "came": came])
}
capture.makeTap(); capture.makeDevice(); capture.start()
say(["ready": Int(getpid())])
let begun = clock()
var (done, next) = (0, begun + 250)
while clock() < begun + seconds * 1000 {
    usleep(10_000)
    let orders = ((try? String(contentsOfFile: words[1], encoding: .utf8)) ?? "").split(separator: "\n").map(String.init)
    while done < orders.count { if orders[done] == "end" { capture.stop(); capture.dropDevice(); capture.dropTap(); exit(0) }; if orders[done] == "beside" { beside() } else { capture.obey(orders[done]) }; done += 1 }
    if words[3] == "heals" || words[3] == "beside" {
        let jumped = queue.sync { jumpedAt }
        if jumped > 0, clock() >= jumped + 100, clock() >= healedAt + 2000 { queue.sync { jumpedAt = 0 }; if words[3] == "beside" { beside() } else { capture.obey("all") }; healedAt = clock() }
    }
    if clock() >= next {
        next = clock() + 250
        let one = queue.sync { let kept = look; look = Look(); return kept }
        say(["at": (clock() - begun).rounded(), "blocks": one.blocks, "frames": one.frames, "silent": one.silent, "micSilent": one.micSilent, "partly": one.partly, "whole": one.whole, "short": one.short,
             "sound": one.sound, "sizes": one.sizes.sorted(), "jumps": one.jumps, "jumped": one.jumped, "longest": one.longest.rounded(), "overloads": one.overloads,
             "rate": read(capture.device, kAudioDevicePropertyActualSampleRate, 0.0)])
    }
}
capture.stop(); capture.dropDevice(); capture.dropTap()
