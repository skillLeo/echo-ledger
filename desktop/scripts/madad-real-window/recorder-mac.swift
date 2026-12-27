// The Mac's own recorder beside the app: the microphone for so many seconds, 16 kHz, one side. It says when it began.
//   recorder-mac <out.wav> <seconds>
import AVFoundation

let given = ProcessInfo.processInfo.environment
guard given["GITHUB_ACTIONS"] == "true", given["RUNNER_ENVIRONMENT"] == "github-hosted" else {
    FileHandle.standardError.write("This records the computer's microphone: it runs on a machine of GitHub's only.\n".data(using: .utf8)!)
    exit(1)
}
let words = CommandLine.arguments
let form: [String: Any] = [AVFormatIDKey: kAudioFormatLinearPCM, AVSampleRateKey: 16_000, AVNumberOfChannelsKey: 1, AVLinearPCMBitDepthKey: 16, AVLinearPCMIsFloatKey: false, AVLinearPCMIsBigEndianKey: false]
let recorder = try AVAudioRecorder(url: URL(fileURLWithPath: words[1]), settings: form)
guard recorder.record() else { print("it did not begin"); exit(1) }
print("{\"from\":\(Int(Date().timeIntervalSince1970 * 1000))}")
fflush(stdout)
Thread.sleep(forTimeInterval: Double(words[2])!)
recorder.stop()
