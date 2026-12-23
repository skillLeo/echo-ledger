//! The relay's runtime: blocking work never takes more threads than MAX_BLOCKING_THREADS, well under the systemd unit's
//! TasksMax (deploy/relay/assist-relay.service), however much of it there is.

use std::sync::Arc;
use std::sync::atomic::{AtomicUsize, Ordering};
use std::time::{Duration, Instant};

#[test]
fn blocking_work_never_runs_on_more_than_64_threads_at_once() {
    let cap = assist_relay::MAX_BLOCKING_THREADS;
    assert_eq!(cap, 64);
    let runtime = assist_relay::runtime().expect("a runtime");
    let running = Arc::new(AtomicUsize::new(0));
    let most = Arc::new(AtomicUsize::new(0));
    runtime.block_on(async {
        let tasks: Vec<_> = (0..cap + 16)
            .map(|_| {
                let (running, most) = (running.clone(), most.clone());
                tokio::task::spawn_blocking(move || {
                    most.fetch_max(running.fetch_add(1, Ordering::SeqCst) + 1, Ordering::SeqCst);
                    // Hold the thread until more than the cap run at once, or two seconds have passed.
                    let until = Instant::now() + Duration::from_secs(2);
                    while running.load(Ordering::SeqCst) <= cap && Instant::now() < until {
                        std::thread::sleep(Duration::from_millis(5));
                    }
                    running.fetch_sub(1, Ordering::SeqCst);
                })
            })
            .collect();
        for task in tasks {
            task.await.expect("the task ran");
        }
    });
    let most = most.load(Ordering::SeqCst);
    assert!(most <= cap, "{most} blocking threads ran at once");
    assert!(most > 1, "blocking work still runs side by side");
}
