//! The names Kotlin calls (`mobile/app/src/main/java/com/echoledger/mobile/madad/keeper/KeeperLibrary.kt`), and nothing
//! else. Text crosses as UTF-8 bytes: Java's own way of handing over text writes an emoji differently.
//!
//! A handle is a [`Call`] that Kotlin made with `create` and gives back with `close`. Between the two one thread uses it.

use jni::JNIEnv;
use jni::objects::{JByteArray, JClass};
use jni::sys::{jboolean, jlong};
use madad_record::keeper::Now;

use crate::call::Call;

fn now(steady_ms: jlong, rec_ms: jlong) -> Now {
    Now { steady_ms: steady_ms.max(0) as u64, rec_ms: rec_ms.max(0) as u64 }
}

fn text(env: &JNIEnv, bytes: &JByteArray) -> String {
    env.convert_byte_array(bytes).ok().and_then(|bytes| String::from_utf8(bytes).ok()).unwrap_or_default()
}

/// Empty (null in Kotlin) when the handle is 0 or the phone has no memory for the answer.
fn with<'a>(env: &JNIEnv<'a>, handle: jlong, work: impl FnOnce(&mut Call) -> String) -> JByteArray<'a> {
    // SAFETY: made by `create`, not closed yet, and used by one thread at a time (above).
    let call = unsafe { (handle as *mut Call).as_mut() };
    call.and_then(|call| env.byte_array_from_slice(work(call).as_bytes()).ok()).unwrap_or_default()
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_keeper_KeeperLibrary_create(_: JNIEnv, _: JClass) -> jlong {
    crate::fault::listen();
    Box::into_raw(Box::<Call>::default()) as jlong
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_keeper_KeeperLibrary_open<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    call: JByteArray<'a>,
    steady_ms: jlong,
    rec_ms: jlong,
    state: JByteArray<'a>,
    hear_all_of_me: jboolean,
) -> JByteArray<'a> {
    let (id, state) = (text(&env, &call), text(&env, &state));
    with(&env, handle, |call| call.open(&id, now(steady_ms, rec_ms), &state, hear_all_of_me != 0))
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_keeper_KeeperLibrary_app<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    steady_ms: jlong,
    rec_ms: jlong,
    input: JByteArray<'a>,
) -> JByteArray<'a> {
    let input = text(&env, &input);
    with(&env, handle, |call| call.app(now(steady_ms, rec_ms), &input))
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_keeper_KeeperLibrary_relay<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    steady_ms: jlong,
    rec_ms: jlong,
    result: JByteArray<'a>,
) -> JByteArray<'a> {
    let result = text(&env, &result);
    with(&env, handle, |call| call.relay(now(steady_ms, rec_ms), &result))
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_keeper_KeeperLibrary_tick<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    steady_ms: jlong,
    rec_ms: jlong,
) -> JByteArray<'a> {
    with(&env, handle, |call| call.tick(now(steady_ms, rec_ms)))
}

/// `from` and `lines`: below 0 for none.
#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_keeper_KeeperLibrary_catchUp<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    from: jlong,
    lines: jlong,
) -> JByteArray<'a> {
    with(&env, handle, |call| call.catch_up(u64::try_from(from).ok(), usize::try_from(lines).ok()))
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_keeper_KeeperLibrary_counts<'a>(env: JNIEnv<'a>, _: JClass<'a>, handle: jlong) -> JByteArray<'a> {
    with(&env, handle, |call| call.counts())
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_keeper_KeeperLibrary_close(_: JNIEnv, _: JClass, handle: jlong) {
    if handle != 0 {
        // SAFETY: made by `create`, and Kotlin forgets the number.
        drop(unsafe { Box::from_raw(handle as *mut Call) });
    }
}

/// `ends`: not a panic that is caught, but the end of the app, as a fault in the sound packer would be.
#[cfg(feature = "trial")]
#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_keeper_KeeperLibrary_breakDown<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    handle: jlong,
    text_of_it: JByteArray<'a>,
    ends: jboolean,
) -> JByteArray<'a> {
    if ends != 0 {
        std::process::abort();
    }
    let said = text(&env, &text_of_it);
    with(&env, handle, |call| call.break_down(&said))
}
