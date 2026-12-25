//! The relay's ear, for tests alone (`trial`): what the phone sent is kept and cut out as the relay does it, so a test in
//! Kotlin (`sound/SoundEar.kt`) hears what arrived.

use jni::JNIEnv;
use jni::objects::{JByteArray, JClass, JShortArray};
use jni::sys::{jint, jlong};
use madad_sound::{Ring, Side, frame};

fn with<T>(ear: jlong, work: impl FnOnce(&mut Ring) -> Option<T>) -> Option<T> {
    // SAFETY: made by `create`, not closed yet, and used by the test's own thread.
    unsafe { (ear as *mut Ring).as_mut() }.and_then(work)
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_sound_SoundEar_create(_: JNIEnv, _: JClass) -> jlong {
    Box::into_raw(Box::new(Ring::new())) as jlong
}

/// The side of the message, 0 or 1; -1 when it is no message of the contract, -2 when the relay has this sound already.
#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_sound_SoundEar_hears(env: JNIEnv, _: JClass, ear: jlong, message: JByteArray) -> jint {
    let Some(message) = env.convert_byte_array(&message).ok().and_then(|bytes| frame::read(&bytes).ok()) else { return -1 };
    let side = jint::from(message.side() == Side::Them);
    with(ear, |ring| ring.push(message).ok()).map_or(-2, |()| side)
}

/// The sound of a side between two places of the recording; null when a piece of it is missing.
#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_sound_SoundEar_heard<'a>(
    env: JNIEnv<'a>,
    _: JClass<'a>,
    ear: jlong,
    side: jint,
    from_ms: jlong,
    to_ms: jlong,
) -> JShortArray<'a> {
    let side = if side == 0 { Side::Me } else { Side::Them };
    let clip = with(ear, |ring| ring.cut(side, from_ms.max(0) as u64, to_ms.max(0) as u64, 0, 0).ok());
    let Some(clip) = clip else { return JShortArray::default() };
    let Ok(samples) = env.new_short_array(clip.samples().len() as jint) else { return JShortArray::default() };
    match env.set_short_array_region(&samples, 0, clip.samples()) {
        Ok(()) => samples,
        Err(_) => JShortArray::default(),
    }
}

#[unsafe(no_mangle)]
pub extern "system" fn Java_com_echoledger_mobile_madad_sound_SoundEar_close(_: JNIEnv, _: JClass, ear: jlong) {
    if ear != 0 {
        // SAFETY: made by `create`, and the test forgets the number.
        drop(unsafe { Box::from_raw(ear as *mut Ring) });
    }
}
