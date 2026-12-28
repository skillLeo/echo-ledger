// A headset that a script can plug in and pull out: a microphone of its own that hears what BlackHole hears. macOS takes it
// for one more device, and when it goes, every program that records from it is told as for a real one.
//   headset in     makes it and takes it as the microphone
//   headset out    it is gone
//   headset two    makes it from two sound cards, one of them with another sample rate, and takes it as the microphone
//   headset one    the second card is no part of it any more, as if it had been pulled out
//   headset both   the second card is there again
import CoreAudio
import Foundation

let uid = "echoledger-test-headset"
let cards = ["BlackHole2ch_UID", "BlackHole16ch_UID"]

func address(_ selector: AudioObjectPropertySelector) -> AudioObjectPropertyAddress {
    AudioObjectPropertyAddress(mSelector: selector, mScope: kAudioObjectPropertyScopeGlobal, mElement: kAudioObjectPropertyElementMain)
}

func device(_ uid: String) -> AudioObjectID {
    var (where_, name, id, size) = (address(kAudioHardwarePropertyTranslateUIDToDevice), uid as CFString, AudioObjectID(0), UInt32(MemoryLayout<AudioObjectID>.size))
    let status = AudioObjectGetPropertyData(AudioObjectID(kAudioObjectSystemObject), &where_, UInt32(MemoryLayout<CFString>.size), &name, &size, &id)
    return status == noErr ? id : 0
}

/** Makes it from these cards, and takes it as the microphone. */
func make(_ parts: [String]) {
    var id = AudioObjectID(0)
    let made = AudioHardwareCreateAggregateDevice([
        kAudioAggregateDeviceNameKey: "A headset", kAudioAggregateDeviceUIDKey: uid,
        kAudioAggregateDeviceSubDeviceListKey: parts.map { [kAudioSubDeviceUIDKey: $0] }, kAudioAggregateDeviceMainSubDeviceKey: parts[0]
    ] as CFDictionary, &id)
    guard made == noErr else { stop("the headset could not be made (\(made))") }
    Thread.sleep(forTimeInterval: 0.5)
    var input = address(kAudioHardwarePropertyDefaultInputDevice)
    let taken = AudioObjectSetPropertyData(AudioObjectID(kAudioObjectSystemObject), &input, 0, nil, UInt32(MemoryLayout<AudioObjectID>.size), &id)
    guard taken == noErr else { stop("the headset is not the microphone (\(taken))") }
}

/** How many of its cards macOS runs now. */
func running(_ id: AudioObjectID) -> Int {
    var (list, size) = (address(kAudioAggregateDevicePropertyActiveSubDeviceList), UInt32(0))
    guard AudioObjectGetPropertyDataSize(id, &list, 0, nil, &size) == noErr else { return 0 }
    return Int(size) / MemoryLayout<AudioObjectID>.size
}

/** It is made of these cards from now on. */
func change(_ parts: [String]) {
    let id = device(uid)
    guard id != 0 else { stop("there is no headset") }
    var (list, names) = (address(kAudioAggregateDevicePropertyFullSubDeviceList), parts as CFArray)
    let changed = AudioObjectSetPropertyData(id, &list, 0, nil, UInt32(MemoryLayout<CFArray>.size), &names)
    guard changed == noErr else { stop("its cards could not be changed (\(changed))") }
    for _ in 0..<60 where running(id) != parts.count { Thread.sleep(forTimeInterval: 0.05) }
    guard running(id) == parts.count else { stop("it has \(running(id)) cards after three seconds, not \(parts.count)") }
}

func stop(_ words: String) -> Never { FileHandle.standardError.write((words + "\n").data(using: .utf8)!); exit(1) }

let given = ProcessInfo.processInfo.environment
guard given["GITHUB_ACTIONS"] == "true", given["RUNNER_ENVIRONMENT"] == "github-hosted" else { stop("This changes the computer's microphone: it runs on a machine of GitHub's only.") }

switch CommandLine.arguments.last {
case "in": make([cards[0]])
case "two":
    let second = device(cards[1])
    guard second != 0 else { stop("there is no second sound card") }
    var (rate, wanted) = (address(kAudioDevicePropertyNominalSampleRate), Float64(44_100))
    let set = AudioObjectSetPropertyData(second, &rate, 0, nil, UInt32(MemoryLayout<Float64>.size), &wanted)
    guard set == noErr else { stop("the second card keeps its sample rate (\(set))") }
    make(cards)
case "one": change([cards[0]])
case "both": change(cards)
case "out":
    let id = device(uid)
    guard id != 0 else { stop("there is no headset") }
    let gone = AudioHardwareDestroyAggregateDevice(id)
    guard gone == noErr else { stop("the headset could not be taken away (\(gone))") }
    // macOS says yes first, and takes it away a moment later.
    for _ in 0..<60 where device(uid) != 0 { Thread.sleep(forTimeInterval: 0.05) }
    guard device(uid) == 0 else { stop("the headset is still there after three seconds") }
default: stop("headset in | out | two | one | both")
}
print("ok")
