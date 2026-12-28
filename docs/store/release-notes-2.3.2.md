# EchoLedger 2.3.2: release notes

For the GitHub release and the downloads page. Computer only (Mac and Windows). The phone app stays 2.3.0.

## Please update if you use the Call Assistant on a computer

This version repairs one mistake of the Call Assistant.

- **Words of a new call could go to the Call Assistant of the recording before.** This could happen in two ways: when a new
  call began while EchoLedger was still saving a long one, and when a call began while the Call Assistant was helping you in a
  voice note or a recording in the room. The words could then appear in the report or the follow-up message of the earlier
  recording, and in what the Call Assistant remembered about that client in the project's Memory. Now the Call Assistant hears
  only the recording it was started for, and it ends when the next recording begins. To have its help in the new call too,
  start it there.
- **Your recordings and transcripts were not mixed.** Only what the Call Assistant wrote could be.

Nothing else changed.

**Is an older report affected?** Did another call begin right after a call, or during a voice note, in which the Call Assistant
helped you? Then read the report of the earlier one again before you send its follow-up message, and look at the
Memory of that project: remove a line that does not belong there.

## Still open on macOS 26

As in 2.3.1: in long recordings, short pieces of the other person can still be missing. In our test of three hours it was about
two minutes in all, the longest piece 8.5 seconds. Your own voice was never missing. For an important call on macOS 26, listen
to the other person in the recording afterwards.

## Installing

**Mac:** quit EchoLedger, open the .dmg and drag EchoLedger to Applications (Replace). macOS may say it can't check the
app: open System Settings › Privacy & Security, scroll down and click **Open Anyway**. The first start can ask for your
Mac password once, to keep you signed in: type it and click **Always Allow**.

**Windows:** run the setup file. If Windows shows "Windows protected your PC", click **More info**, then **Run anyway**.

Your recordings and settings stay.
