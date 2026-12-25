//! Work that may break without taking the app with it (`madad::apart`). These tests are a program of their own: the panic
//! hook belongs to the whole process, and other tests of the crate set one too.

use std::panic;
use std::sync::mpsc::{Sender, channel};
use std::sync::{Arc, Mutex, MutexGuard};
use std::thread;
use std::time::Duration;

use desktop_lib::madad::apart::{Apart, Broke, guarded};

/// The hook belongs to the whole process, so these tests go one after another.
fn alone() -> MutexGuard<'static, ()> {
    static ONE: Mutex<()> = Mutex::new(());
    ONE.lock().unwrap_or_else(|p| p.into_inner())
}

fn unknown() -> Broke {
    Broke("an unknown place".into())
}

#[test]
fn the_work_is_done_in_order_on_a_thread_of_its_own() {
    let _alone = alone();
    let here = thread::current().id();
    let (mut list, there) =
        Apart::start("el-test-apart", || (Vec::new(), thread::current().id())).unwrap();
    assert_ne!(there, here);
    for k in 0..5 {
        assert_eq!(
            list.with(move |list| (list.push(k), thread::current().id()).1),
            Ok(there)
        );
    }
    assert_eq!(list.with(|list| list.clone()), Ok(vec![0, 1, 2, 3, 4]));
}

#[test]
fn a_panic_is_told_with_its_place_and_never_with_its_text() {
    let _alone = alone();
    let (mut text, ()) = Apart::start("el-test-apart", || ("ü".to_string(), ())).unwrap();
    // Cuts the letter in two: the panic's own text would print it.
    let broke = text.with(|text| text[..1].len()).unwrap_err();
    assert!(broke.0.contains("madad_apart.rs:"), "{broke:?}");
    assert!(!format!("{broke:?}").contains('ü'));
    // It is asked nothing any more, and nobody waits for it.
    assert_eq!(text.with(|text| text.len()), Err(unknown()));
}

#[test]
fn what_breaks_while_it_is_made_is_told_too() {
    let _alone = alone();
    let broke = Apart::<String>::start("el-test-apart", || -> (String, ()) {
        panic!("the words of a call")
    })
    .err()
    .unwrap();
    assert!(broke.0.contains("madad_apart.rs:"), "{broke:?}");
}

#[test]
fn a_panic_anywhere_else_goes_to_the_hook_from_before() {
    let _alone = alone();
    // The first of these threads puts the hook in place, if no other test has.
    drop(Apart::start("el-test-apart", || ((), ())).unwrap());
    let ours = panic::take_hook();
    let heard: Arc<Mutex<Vec<String>>> = Arc::default();
    let into = heard.clone();
    // A hook in front that notes where it was called, as an error report would.
    panic::set_hook(Box::new(move |_| {
        into.lock()
            .unwrap()
            .push(thread::current().name().unwrap_or_default().to_string())
    }));
    // While another hook stands in the place of ours, the one who waits is told all the same.
    let (mut one, ()) = Apart::start("el-test-apart", || ((), ())).unwrap();
    let broke = one.with(|_| panic!("the words of a call"));
    let _ = thread::Builder::new()
        .name("el-test-other".into())
        .spawn(|| panic!("another part of the app"))
        .unwrap()
        .join();
    panic::set_hook(ours);
    assert_eq!(broke, Err(unknown()));
    assert_eq!(*heard.lock().unwrap(), ["el-test-apart", "el-test-other"]);
}

#[test]
fn dropping_it_ends_its_thread_and_what_lives_there() {
    struct Gone(Sender<()>);
    impl Drop for Gone {
        fn drop(&mut self) {
            let _ = self.0.send(());
        }
    }
    let _alone = alone();
    let (gone, waits) = channel();
    let (one, ()) = Apart::start("el-test-apart", move || (Gone(gone), ())).unwrap();
    drop(one);
    waits
        .recv_timeout(Duration::from_secs(20))
        .expect("dropped with its thread");
}

#[test]
fn a_guarded_thread_that_breaks_is_told_once_and_one_that_ends_never() {
    let _alone = alone();
    let (tells, heard) = channel();
    let tell = |tells: Sender<Broke>| move |broke| drop(tells.send(broke));
    let (does, done) = channel();
    let work = move || does.send(()).expect("the test waits");
    guarded("el-test-guarded", work, tell(tells.clone())).unwrap();
    done.recv_timeout(Duration::from_secs(20)).expect("done");
    let work = || panic!("the words of a call");
    guarded("el-test-guarded", work, tell(tells)).unwrap();
    // Both threads are over when nobody can tell anything any more.
    let told: Vec<Broke> = heard.iter().collect();
    assert_eq!(told.len(), 1, "{told:?}");
    assert!(told[0].0.contains("madad_apart.rs:"), "{told:?}");
}
