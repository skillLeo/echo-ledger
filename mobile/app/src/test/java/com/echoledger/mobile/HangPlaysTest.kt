package com.echoledger.mobile

import java.io.File
import java.lang.management.ManagementFactory
import org.junit.runner.Description
import org.junit.runner.RunWith
import org.junit.runner.notification.RunListener
import org.junit.runner.notification.RunNotifier
import org.junit.runners.Suite

private val order = listOf(
    "net.SttRefusalsTest",
    "net.UploadPolicyTest",
    "notify.ReadyWatchWorkerTest",
    "overlay.AssistCardShotTest",
    "overlay.CaptionNoticeShotsTest",
    "overlay.CaptionSeePlansTest",
    "overlay.PillPlacementTest",
    "readonly.ReadOnlyRunnerTest",
    "readonly.ReadOnlyServerTest",
    "readonly.ReadOnlyTest",
    "recording.AutoRecordKeeperTest",
    "recording.CaptureTestClassifyTest",
    "recording.SlotPairerTest",
    "share.FileImportTest",
    "share.ShareIntentParserTest",
    "share.ShareIntoPrepTest",
    "shortcuts.AppShortcutsTest",
    "translate.TranslateLogicTest",
    "translate.WatchTranslateStartTest",
    "ui.AppLockMachineTest",
    "ui.AppearanceTest",
    "ui.ClassicSweepSplitScreenTest",
    "ui.ClassicTrashTimeTest",
    "ui.MotionAndIconsTest",
    "ui.ObscuredTouchesTest"
)

/** The classes of the process that stood still, in their order, with the one it stood still in as the last. */
class HangSuite(type: Class<*>) :
    Suite(type, order.map { Class.forName("com.echoledger.mobile.$it", false, HangSuite::class.java.classLoader) }.toTypedArray()) {
    override fun run(notifier: RunNotifier) {
        val watch = Watch()
        notifier.addListener(watch)
        watch.start()
        try {
            super.run(notifier)
        } finally {
            watch.over = true
        }
    }
}

private class Watch : RunListener() {
    @Volatile var over = false

    @Volatile private var since = System.nanoTime()

    @Volatile private var doing = "nothing yet"

    override fun testStarted(description: Description) {
        doing = "in " + description.displayName
        since = System.nanoTime()
    }

    override fun testFinished(description: Description) {
        doing = "after " + description.displayName
        since = System.nanoTime()
    }

    fun start() {
        kotlin.concurrent.thread(isDaemon = true, name = "watch") {
            while (!over) {
                Thread.sleep(1_000)
                val quiet = (System.nanoTime() - since) / 1_000_000_000
                if (!over && quiet >= 120) stoodStill(quiet)
            }
        }
    }

    private fun threads() = Thread.getAllStackTraces().entries.sortedBy { it.key.name }.joinToString("\n\n") { (thread, frames) ->
        "${thread.name} ${thread.state} daemon=${thread.isDaemon}\n" + frames.joinToString("\n") { "    at $it" }
    }

    private fun stoodStill(quiet: Long) {
        val memory = Runtime.getRuntime()
        val gc = ManagementFactory.getGarbageCollectorMXBeans().joinToString { "${it.name} ${it.collectionCount} times ${it.collectionTime} ms" }
        val first = threads()
        Thread.sleep(5_000)
        val said = "STOOD STILL $quiet s $doing, " +
            "heap ${(memory.totalMemory() - memory.freeMemory()) shr 20} of ${memory.maxMemory() shr 20} MB, $gc\n\n" +
            first + "\n\n===== 5 s later =====\n\n" + threads()
        val safe = said.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;").replace("\"", "&quot;")
        File("build/test-results/testFullDebugUnitTest").apply { mkdirs() }.resolve("HANG-${ProcessHandle.current().pid()}.xml").writeText(
            "<testsuite tests=\"1\"><testcase classname=\"Hang\" name=\"stood still\"><failure>$safe</failure></testcase></testsuite>"
        )
        Runtime.getRuntime().halt(3)
    }
}

@RunWith(HangSuite::class)
class HangPlays01Test

@RunWith(HangSuite::class)
class HangPlays02Test

@RunWith(HangSuite::class)
class HangPlays03Test

@RunWith(HangSuite::class)
class HangPlays04Test

@RunWith(HangSuite::class)
class HangPlays05Test

@RunWith(HangSuite::class)
class HangPlays06Test

@RunWith(HangSuite::class)
class HangPlays07Test

@RunWith(HangSuite::class)
class HangPlays08Test

@RunWith(HangSuite::class)
class HangPlays09Test

@RunWith(HangSuite::class)
class HangPlays10Test

@RunWith(HangSuite::class)
class HangPlays11Test

@RunWith(HangSuite::class)
class HangPlays12Test

@RunWith(HangSuite::class)
class HangPlays13Test

@RunWith(HangSuite::class)
class HangPlays14Test

@RunWith(HangSuite::class)
class HangPlays15Test
