package com.echoledger.mobile.notify

import android.content.Context
import com.echoledger.mobile.core.StorageRules
import com.echoledger.mobile.net.StorageWatch

/**
 * The safety net's reminders (STO-C): with N the plan's `full_device_days`, a notification on days N-2, N-1 and N that
 * the oldest held recording has waited, then once when it has waited longer. Each stage once, remembered on the phone
 * for that wait (a new wait starts over). They open Free up space; nothing is deleted by itself.
 */
object StorageReminders {
    private const val PREFS = "storage_reminders"
    private const val WAIT = "wait"
    private const val SHOWN = "shown"

    /** Posts the reminder due now, if any; the one posted, or null. */
    fun post(context: Context, nowMs: Long = StorageWatch.clock()): StorageRules.Reminder? {
        val held = StorageWatch.held(context)
        val oldest = held.firstOrNull()?.storageHeldAt ?: return null
        val days = StorageWatch.known(context)?.fullDeviceDays?.takeIf { it > 0 }
            ?: held.firstOrNull()?.storageHeldDays
            ?: return null
        val p = context.getSharedPreferences(PREFS, Context.MODE_PRIVATE)
        val shown = if (p.getLong(WAIT, -1) == oldest) p.getStringSet(SHOWN, emptySet()).orEmpty() else emptySet()
        val due = StorageRules.reminderDue(oldest, days, nowMs, shown) ?: return null
        when (due) {
            is StorageRules.Reminder.Day -> Notifications.storageReminder(context, held.size, due.days, over = false)

            StorageRules.Reminder.Over -> Notifications.storageReminder(
                context,
                held.count { it.storageHeldAt != null && StorageRules.heldTooLong(it.storageHeldAt, days, nowMs) },
                days,
                over = true
            )
        }
        p.edit().putLong(WAIT, oldest).putStringSet(SHOWN, shown + due.key).apply()
        return due
    }
}
