// A headset that a script can plug in and pull out: a microphone of its own that hears what BlackHole hears. macOS takes it
// for one more device, and when it goes, every program that records from it is told as for a real one.
//   headset in     makes it and takes it as the microphone
//   headset out    it is gone
import CoreAudio
import Foundation

let uid = "echoledger-test-headset"

func address(_ selector: AudioObjectPropertySelector) -> AudioObjectPropertyAddress {
    AudioObjectPropertyAddress(mSelector: selector, mScope: kAudioObjectPropertyScopeGlobal, mElement: kAudioObjectPropertyElementMain)
}

func device(_ uid: String) -> AudioObjectID {
    var (where_, name, id, size) = (address(kAudioHardwarePropertyTranslateUIDToDevice), uid as CFString, AudioObjectID(0), UInt32(MemoryLayout<AudioObjectID>.size))
    let status = AudioObjectGetPropertyData(AudioObjectID(kAudioObjectSystemObject), &where_, UInt32(MemoryLayout<CFString>.size), &name, &size, &id)
    return status == noErr ? id : 0
}

func stop(_ words: String) -> Never { FileHandle.standardError.write((words + "\n").data(using: .utf8)!); exit(1) }

let given = ProcessInfo.processInfo.environment
guard given["GITHUB_ACTIONS"] == "true", given["RUNNER_ENVIRONMENT"] == "github-hosted" else { stop("This changes the computer's microphone: it runs on a machine of GitHub's only.") }

switch CommandLine.arguments.last {
case "in":
    var id = AudioObjectID(0)
    let made = AudioHardwareCreateAggregateDevice([
        kAudioAggregateDeviceNameKey: "A headset", kAudioAggregateDeviceUIDKey: uid,
        kAudioAggregateDeviceSubDeviceListKey: [[kAudioSubDeviceUIDKey: "BlackHole2ch_UID"]], kAudioAggregateDeviceMainSubDeviceKey: "BlackHole2ch_UID"
    ] as CFDictionary, &id)
    guard made == noErr else { stop("the headset could not be made (\(made))") }
    Thread.sleep(forTimeInterval: 0.5)
    var input = address(kAudioHardwarePropertyDefaultInputDevice)
    let taken = AudioObjectSetPropertyData(AudioObjectID(kAudioObjectSystemObject), &input, 0, nil, UInt32(MemoryLayout<AudioObjectID>.size), &id)
    guard taken == noErr else { stop("the headset is not the microphone (\(taken))") }
case "out":
    let id = device(uid)
    guard id != 0 else { stop("there is no headset") }
    let gone = AudioHardwareDestroyAggregateDevice(id)
    guard gone == noErr else { stop("the headset could not be taken away (\(gone))") }
    // macOS says yes first, and takes it away a moment later.
    for _ in 0..<60 where device(uid) != 0 { Thread.sleep(forTimeInterval: 0.05) }
    guard device(uid) == 0 else { stop("the headset is still there after three seconds") }
default: stop("headset in | out")
}
print("ok")
