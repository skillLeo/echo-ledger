//! The names Kotlin calls (`mobile/app/src/main/java/com/echoledger/mobile/madad/`: `keeper/KeeperLibrary.kt` and
//! `sound/SoundLibrary.kt`), and nothing else. Text crosses as UTF-8 bytes: Java's own way of handing over text writes an
//! emoji differently. Sound crosses in memory outside the collector's reach, so no copy of it stays behind.
//!
//! A handle is a [`Call`] or a [`Door`] that Kotlin made with `create` and gives back with `close`. Between the two one
//! thread uses it.

use jni::JNIEnv;
use jni::objects::{JByteArray, JByteBuffer, JClass};
use jni::sys::{jboolean, jint, jlong};
use madad_record::keeper::Now;

use crate::call::Call;
use crate::sound::{Door, Place};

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

/// 0 when the handle is 0.
fn door<T: Default>(handle: jlong, work: impl FnOnce(&mut Door) -> T) -> T {
    // SAFETY: made by `create`, not closed yet, and used by one thread at a time (above).
    unsafe { (handle as *mut Door).as_mut() }.map(work).unwrap_or_default()
}

/// The memory of a direct buffer.
///
/// # Safety
/// Only while Kotlin holds the buffer and nobody else reads or writes it: during one call, by the thread that made it.
unsafe fn memory<'a>(env: &JNIEnv, buffer: &JByteBuffer) -> &'a mut [u8] {
    match (env.get_direct_buffer_address(buffer), env.get_direct_buffer_capacity(buffer)) {
        // SAFETY: the address and the length are the buffer's own.
        (Ok(address), Ok(length)) if !address.is_null() => unsafe { std::slice::from_raw_parts_mut(address, length) },
        _ => &mut [],
    }
}

fn whole(number: jlong) -> u64 {
    number.max(0) as u64
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_sound_SoundLibrary_create(_: JNIEnv, _: JClass) -> jlong {
    crate::fault::listen();
    Box::into_raw(Box::<Door>::default()) as jlong
}

/// `sound`: 20 ms of both sides; `me`, `them`: whether that side is in it.
#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_sound_SoundLibrary_push(
    env: JNIEnv,
    _: JClass,
    handle: jlong,
    now_ms: jlong,
    start_ms: jlong,
    piped_from: jlong,
    piped_to: jlong,
    me: jboolean,
    them: jboolean,
    sound: JByteBuffer,
) {
    // SAFETY: the connection's thread holds the piece while it is here.
    let sound = unsafe { memory(&env, &sound) };
    let place = Place { start_ms: whole(start_ms), piped: (whole(piped_from), whole(piped_to)) };
    door(handle, |door| door.push(whole(now_ms), place, [me != 0, them != 0], sound));
}

/// `to` below 0: the side is still away.
#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_sound_SoundLibrary_hole(_: JNIEnv, _: JClass, handle: jlong, side: jint, from: jlong, to: jlong) {
    door(handle, |door| door.hole(side.max(0) as usize, whole(from), u64::try_from(to).ok()));
}

/// Writes the next message into `message`; how long it is, 0 for none.
#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_sound_SoundLibrary_take(
    env: JNIEnv,
    _: JClass,
    handle: jlong,
    now_ms: jlong,
    flush: jboolean,
    message: JByteBuffer,
) -> jint {
    // SAFETY: the connection's own buffer, used by its thread alone.
    let message = unsafe { memory(&env, &message) };
    door(handle, |door| door.take(whole(now_ms), flush != 0, message)) as jint
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_sound_SoundLibrary_waitingMs(_: JNIEnv, _: JClass, handle: jlong) -> jlong {
    door(handle, |door| door.waiting_ms()) as jlong
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_sound_SoundLibrary_thrownMs(_: JNIEnv, _: JClass, handle: jlong) -> jlong {
    door(handle, |door| door.thrown_ms()) as jlong
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_sound_SoundLibrary_forget(_: JNIEnv, _: JClass, handle: jlong) {
    door(handle, |door| door.forget());
}

/// Where the packer broke since the last question, the place in the code alone; null when it did not.
#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_sound_SoundLibrary_fault<'a>(env: JNIEnv<'a>, _: JClass<'a>, handle: jlong) -> JByteArray<'a> {
    let place = door(handle, |door| door.fault());
    place.and_then(|place| env.byte_array_from_slice(place.as_bytes()).ok()).unwrap_or_default()
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_sound_SoundLibrary_close(_: JNIEnv, _: JClass, handle: jlong) {
    if handle != 0 {
        // SAFETY: made by `create`, and Kotlin forgets the number.
        drop(unsafe { Box::from_raw(handle as *mut Door) });
    }
}
