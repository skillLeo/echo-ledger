package com.echoledger.mobile.madad.keeper

import java.io.File
import kotlin.system.exitProcess
import kotlinx.serialization.json.Json
import kotlinx.serialization.json.jsonObject
import kotlinx.serialization.json.jsonPrimitive
import kotlinx.serialization.json.long

/**
 * The invented call once more (services/madad-phone/tests/call.jsonl), through the app as R8 leaves it: were a class or a
 * name of the library lost there, it would show here and nowhere else. The virtual phone starts it without the app:
 *
 *     CLASSPATH=<apk> app_process -Djava.library.path=<folder> / com.echoledger.mobile.madad.keeper.Trial <folder>
 *
 * Only in a build with `-PmadadTrial`, which nobody gets (mobile/app/build.gradle.kts).
 */
internal object Trial {
    private const val START = 5_000_000L

    /** Nowhere else in the app: the phone's log is searched for it. */
    private const val SAID = "seven camels for the blue door"

    @JvmStatic
    fun main(args: Array<String>) {
        val folder = File(args[0])
        check(Keeper.load()) { "no library" }
        val steps = File(folder, "call.jsonl").readLines().map { Json.parseToJsonElement(it).jsonObject }
        val handle = KeeperLibrary.create()
        var messages = 0
        var jobs = 0
        val answers = steps.joinToString("") { step ->
            val at = step.getValue("at").jsonPrimitive.long
            val text = step.getValue("text").jsonPrimitive.content.encodeToByteArray()
            val answer = when (step.getValue("from").jsonPrimitive.content) {
                "open" -> KeeperLibrary.open(handle, "c_1".encodeToByteArray(), START + at, at, text, true)
                "app" -> KeeperLibrary.app(handle, START + at, at, text)
                "relay" -> KeeperLibrary.relay(handle, START + at, at, text)
                else -> KeeperLibrary.tick(handle, START + at, at)
            }
            val given = KeeperAnswer.read(answer) as KeeperAnswer.Given
            messages += given.leaves.count { it is KeptMessage }
            jobs += given.leaves.count { it is KeptJob }
            answer!!.decodeToString()
        }
        val same = answers == File(folder, "call.answers").readText()
        val broke = KeeperAnswer.read(KeeperLibrary.breakDown(handle, SAID.encodeToByteArray(), false))
        KeeperLibrary.close(handle)
        println(
            "${steps.size} steps, $messages messages, $jobs jobs, same as the crate: $same, broke: ${(broke as? KeeperAnswer.Broke)?.place}"
        )
        exitProcess(if (same && steps.size > 150 && messages > steps.size / 2 && jobs > 0 && broke is KeeperAnswer.Broke) 0 else 1)
    }
}
