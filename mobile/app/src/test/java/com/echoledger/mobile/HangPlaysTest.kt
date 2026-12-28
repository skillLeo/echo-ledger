package com.echoledger.mobile

import java.io.File
import java.lang.management.ManagementFactory
import org.junit.runner.Description
import org.junit.runner.RunWith
import org.junit.runner.notification.RunListener
import org.junit.runner.notification.RunNotifier
import org.junit.runners.Suite

/** The classes of the process that stood still, in their order, then the one it stood still in, again and again. */
class HangSuite(type: Class<*>) : Suite(type, plays()) {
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

    private class Watch : RunListener() {
        @Volatile var over = false

        @Volatile private var since = System.nanoTime()

        @Volatile private var doing = "nothing yet"

        @Volatile private var plays = 0

        override fun testStarted(description: Description) {
            doing = "in " + description.displayName
            if (SUSPECT in description.className) plays++
            since = System.nanoTime()
        }

        override fun testFinished(description: Description) {
            doing = "after " + description.displayName
            since = System.nanoTime()
        }

        fun start() {
            // From the 80th test of the suspect on the machine is busy.
            repeat(Runtime.getRuntime().availableProcessors() * 2) {
                kotlin.concurrent.thread(isDaemon = true, name = "load-$it") {
                    while (!over) if (plays in 80..160 || plays > 200) Math.sqrt(System.nanoTime().toDouble()) else Thread.sleep(50)
                }
            }
            kotlin.concurrent.thread(isDaemon = true, name = "watch") {
                while (!over) {
                    Thread.sleep(1_000)
                    val quiet = (System.nanoTime() - since) / 1_000_000_000
                    if (!over && quiet >= 120) stoodStill(quiet)
                }
            }
        }

        private fun threads() = Thread.getAllStackTraces().entries.filter { !it.key.name.startsWith("load-") }.sortedBy { it.key.name }
            .joinToString("\n\n") { (thread, frames) ->
                "${thread.name} ${thread.state} daemon=${thread.isDaemon}\n" + frames.joinToString("\n") { "    at $it" }
            }

        private fun stoodStill(quiet: Long) {
            val memory = Runtime.getRuntime()
            val gc = ManagementFactory.getGarbageCollectorMXBeans().joinToString { "${it.name} ${it.collectionCount} times ${it.collectionTime} ms" }
            val first = threads()
            Thread.sleep(5_000)
            val said = "STOOD STILL $quiet s $doing, test $plays of the suspect, " +
                "heap ${(memory.totalMemory() - memory.freeMemory()) shr 20} of ${memory.maxMemory() shr 20} MB, $gc\n\n" +
                first + "\n\n===== 5 s later =====\n\n" + threads()
            val safe = said.replace("&", "&amp;").replace("<", "&lt;").replace(">", "&gt;").replace("\"", "&quot;")
            File("build/test-results/testFullDebugUnitTest").apply { mkdirs() }.resolve("HANG.xml").writeText(
                "<testsuite tests=\"1\"><testcase classname=\"Hang\" name=\"stood still\"><failure>$safe</failure></testcase></testsuite>"
            )
            Runtime.getRuntime().halt(3)
        }
    }

    companion object {
        private const val SUSPECT = "ObscuredTouchesTest"

        private val before = listOf(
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
            "ui.MotionAndIconsTest"
        )

        private fun plays(): Array<Class<*>> {
            val short = listOf("ui.ClassicTrashTimeTest", "ui.MotionAndIconsTest", "ui.$SUSPECT")
            val names = before + List(30) { "ui.$SUSPECT" } + List(30) { short }.flatten()
            return names.map { Class.forName("com.echoledger.mobile.$it", false, HangSuite::class.java.classLoader) }.toTypedArray()
        }
    }
}

@RunWith(HangSuite::class)
class HangPlaysTest
